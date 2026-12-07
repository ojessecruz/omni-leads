<?php

use App\Enums\IntegrationProvider;
use App\Enums\LeadStatus;
use App\Events\LeadStatusChanged;
use App\Jobs\EnrichLeadJob;
use App\Jobs\SendWhatsAppJob;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Models\WhatsAppConversation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

function apiLead(User $user, array $attributes = []): Lead
{
    return Lead::factory()->for(Icp::factory()->for(Project::factory()->for($user)))->create($attributes);
}

test('API de leads exige token com permissão de leitura', function () {
    $this->getJson('/api/leads')->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create(), ['conversations:read']);
    $this->getJson('/api/leads')->assertForbidden();
});

test('lista só leads dos projetos do usuário com filtros de projeto, ICP, status, score e data', function () {
    $user = User::factory()->create();
    $qualified = apiLead($user, ['status' => LeadStatus::Qualified, 'score' => 80]);
    $contacted = apiLead($user, ['status' => LeadStatus::Contacted, 'score' => 40]);
    $old = apiLead($user, ['status' => LeadStatus::New, 'score' => 90]);
    $old->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
    apiLead(User::factory()->create()); // someone else's

    Sanctum::actingAs($user, ['leads:read']);

    $this->getJson('/api/leads')->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/leads?project_id='.$qualified->project_id)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $qualified->id);
    $this->getJson('/api/leads?icp_id='.$contacted->icp_id)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $contacted->id);
    $this->getJson('/api/leads?status=qualified,contacted')->assertJsonCount(2, 'data');
    $this->getJson('/api/leads?status[]=new')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
    $this->getJson('/api/leads?min_score=80')->assertJsonCount(2, 'data');
    $this->getJson('/api/leads?updated_since='.urlencode(now()->subDay()->toIso8601String()))->assertJsonCount(2, 'data');
    $this->getJson('/api/leads?status=quente')->assertJsonValidationErrors('status.0');
});

test('detalhe do lead traz projeto, ICPs, fontes e conversas; lead de outro usuário dá 404', function () {
    $user = User::factory()->create();
    $lead = apiLead($user, ['score' => 72]);
    $conversation = WhatsAppConversation::factory()->for($user)->create();
    $conversation->leads()->attach($lead);
    $other = apiLead(User::factory()->create());
    Sanctum::actingAs($user, ['leads:read']);

    $this->getJson("/api/leads/{$lead->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $lead->id)
        ->assertJsonPath('data.score', 72)
        ->assertJsonPath('data.project.id', $lead->project_id)
        ->assertJsonPath('data.icps.0.id', $lead->icp_id)
        ->assertJsonPath('data.conversation_ids', [$conversation->id])
        ->assertJsonPath('data.whatsapp_scheduled_for', null);

    $this->getJson("/api/leads/{$other->id}")->assertNotFound();
});

test('mudar o status pela API dispara o evento só quando muda e exige permissão de escrita', function () {
    Event::fake([LeadStatusChanged::class]);
    $user = User::factory()->create();
    $lead = apiLead($user, ['status' => LeadStatus::Qualified]);

    Sanctum::actingAs($user, ['leads:read']);
    $this->patchJson("/api/leads/{$lead->id}", ['status' => 'discarded'])->assertForbidden();

    Sanctum::actingAs($user, ['leads:write']);
    $this->patchJson("/api/leads/{$lead->id}", ['status' => 'quente'])->assertJsonValidationErrors('status');
    $this->patchJson("/api/leads/{$lead->id}", ['status' => 'discarded'])
        ->assertOk()
        ->assertJsonPath('data.status', 'discarded');
    $this->patchJson("/api/leads/{$lead->id}", ['status' => 'discarded'])->assertOk();

    expect($lead->fresh()->status)->toBe(LeadStatus::Discarded);
    Event::assertDispatchedTimes(LeadStatusChanged::class, 1);
    Event::assertDispatched(LeadStatusChanged::class, fn ($e) => $e->lead->is($lead) && $e->from === LeadStatus::Qualified);
});

test('primeiro WhatsApp pela API usa o modelo do projeto quando não vem texto e devolve o horário agendado', function () {
    Queue::fake();
    $user = User::factory()->create();
    connectIntegration($user, IntegrationProvider::Evolution);
    $lead = apiLead($user, ['company_name' => 'Padaria Sol']);
    $lead->project->update(['whatsapp_template' => 'Olá, {empresa}!']);
    Sanctum::actingAs($user, ['leads:write']);

    $response = $this->postJson("/api/leads/{$lead->id}/whatsapp")
        ->assertStatus(202)
        ->assertJsonPath('status', 'scheduled');

    expect($response->json('scheduled_for'))->not->toBeNull();
    Queue::assertPushed(SendWhatsAppJob::class, fn ($job) => $job->text === 'Olá, Padaria Sol!');

    // Already scheduled: a second one is refused.
    $this->postJson("/api/leads/{$lead->id}/whatsapp", ['text' => 'Oi de novo'])->assertJsonValidationErrors('text');
    Queue::assertPushed(SendWhatsAppJob::class, 1);
});

test('primeiro WhatsApp pela API recusa lead que já tem conversa ou sem WhatsApp conectado', function () {
    Queue::fake();
    $user = User::factory()->create();
    $lead = apiLead($user);
    Sanctum::actingAs($user, ['leads:write']);

    $this->postJson("/api/leads/{$lead->id}/whatsapp", ['text' => 'Oi'])
        ->assertJsonValidationErrors(['text' => 'WhatsApp is not connected']);

    connectIntegration($user, IntegrationProvider::Evolution);
    WhatsAppConversation::factory()->for($user)->create()->leads()->attach($lead);

    $this->postJson("/api/leads/{$lead->id}/whatsapp", ['text' => 'Oi'])
        ->assertJsonValidationErrors(['text' => 'already has a conversation']);

    Queue::assertNothingPushed();
});

function apiIcp(User $user): Icp
{
    return Icp::factory()->for(Project::factory()->for($user))->create();
}

test('criar lead pela API exige permissão de criação, ICP do usuário e um contato', function () {
    Queue::fake();
    $user = User::factory()->create();
    $icp = apiIcp($user);
    $othersIcp = apiIcp(User::factory()->create());

    Sanctum::actingAs($user, ['leads:write']);
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '5511987654321'])->assertForbidden();

    Sanctum::actingAs($user, ['leads:create']);
    $this->postJson('/api/leads', ['icp_id' => $othersIcp->id, 'phone' => '5511987654321'])->assertJsonValidationErrors('icp_id');
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'name' => 'Ana'])->assertJsonValidationErrors('phone');
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => 'não sei'])->assertJsonValidationErrors('phone');
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '(--) ----.----'])->assertJsonValidationErrors('phone');
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'email' => 'ana@acme.com', 'whatsapp_text' => 'Oi'])->assertJsonValidationErrors('phone');

    expect(Lead::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('cria lead que as buscas não acharam, enfileira o enriquecimento e mescla pelo telefone na segunda vez', function () {
    Queue::fake();
    $user = User::factory()->create();
    $icp = apiIcp($user);
    Sanctum::actingAs($user, ['leads:create']);

    $created = $this->postJson('/api/leads', [
        'icp_id' => $icp->id,
        'name' => 'Ana Souza',
        'phone' => '+55 (11) 98765-4321',
        'country' => 'BR',
        'external_id' => 'signup-42',
    ])
        ->assertCreated()
        ->assertJsonPath('data.phone', '5511987654321')
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.sources', ['api'])
        ->assertJsonPath('data.icp.id', $icp->id)
        ->assertJsonPath('whatsapp', null);

    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '5511987654321', 'email' => 'Ana@Acme.com'])
        ->assertOk()
        ->assertJsonPath('data.id', $created->json('data.id'))
        ->assertJsonPath('data.email', 'ana@acme.com');

    expect(Lead::count())->toBe(1);
    Queue::assertPushed(EnrichLeadJob::class, 2);
});

test('criar lead com whatsapp_text agenda o primeiro contato e nunca escreve para outro telefone', function () {
    Queue::fake();
    $user = User::factory()->create();
    $icp = apiIcp($user);
    Sanctum::actingAs($user, ['leads:create']);
    $payload = ['icp_id' => $icp->id, 'phone' => '5511987654321', 'email' => 'ana@acme.com', 'whatsapp_text' => 'Oi Ana, vi que você não terminou o cadastro.'];

    // Without WhatsApp nothing is saved, so the bot can simply retry later.
    $this->postJson('/api/leads', $payload)->assertJsonValidationErrors(['whatsapp_text' => 'WhatsApp is not connected']);
    expect(Lead::count())->toBe(0);

    connectIntegration($user, IntegrationProvider::Evolution);

    $response = $this->postJson('/api/leads', $payload)
        ->assertCreated()
        ->assertJsonPath('whatsapp.status', 'scheduled');

    expect($response->json('whatsapp.scheduled_for'))->not->toBeNull()
        ->and($response->json('data.whatsapp_scheduled_for'))->toBe($response->json('whatsapp.scheduled_for'));
    Queue::assertPushed(SendWhatsAppJob::class, fn ($job) => $job->leadId === $response->json('data.id') && $job->text === $payload['whatsapp_text']);

    // Same email, another phone: merged into the existing lead, which keeps its number, so nothing goes out.
    $this->postJson('/api/leads', [...$payload, 'phone' => '5521912345678'])
        ->assertOk()
        ->assertJsonPath('whatsapp.status', 'refused')
        ->assertJsonPath('whatsapp.error', fn (string $error) => str_contains($error, '5511987654321'));

    Queue::assertPushed(SendWhatsAppJob::class, 1);
});

test('telefone brasileiro sem 55 ganha o DDI pelo ICP de um país só e o primeiro WhatsApp é agendado para ele', function () {
    Queue::fake();
    $user = User::factory()->create();
    connectIntegration($user, IntegrationProvider::Evolution);
    $icp = apiIcp($user); // countries: BR
    Sanctum::actingAs($user, ['leads:create']);

    $response = $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '(18) 98152-9635', 'email' => 'ana@acme.com', 'whatsapp_text' => 'Oi Ana'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '5518981529635')
        ->assertJsonPath('data.country', 'BR')
        ->assertJsonPath('whatsapp.status', 'scheduled');

    Queue::assertPushed(SendWhatsAppJob::class, fn ($job) => $job->leadId === $response->json('data.id'));
});

test('sem country e com ICP de vários países o telefone fica como veio; com country BR ganha o 55', function () {
    Queue::fake();
    $user = User::factory()->create();
    $icp = apiIcp($user);
    $icp->update(['criteria' => [...$icp->criteria, 'countries' => ['BR', 'PT']]]);
    Sanctum::actingAs($user, ['leads:create']);

    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '18981529635'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '18981529635')
        ->assertJsonPath('data.country', 'XX');

    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '(21) 3333-4444', 'country' => 'br'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '552133334444')
        ->assertJsonPath('data.country', 'BR');
});

test('corrigir telefone e país pela API limpa a checagem de WhatsApp, mantém o status e libera o reenvio', function () {
    Queue::fake();
    Event::fake([LeadStatusChanged::class]);
    $user = User::factory()->create();
    connectIntegration($user, IntegrationProvider::Evolution);
    $lead = apiLead($user, ['phone' => '18981529635', 'country' => 'XX', 'whatsapp_valid' => false, 'status' => LeadStatus::Qualified]);
    $lead->icp->update(['criteria' => [...$lead->icp->criteria, 'countries' => []]]);
    $lead->sources()->create(['driver' => 'whatsapp_outbound', 'external_id' => 'first-try', 'raw_payload' => ['text' => 'Oi Ana', 'error' => 'Evolution responded 400: exists false']]);
    Sanctum::actingAs($user, ['leads:write']);

    $this->patchJson("/api/leads/{$lead->id}", [])->assertJsonValidationErrors('status');

    $this->patchJson("/api/leads/{$lead->id}", ['phone' => '(18) 98152-9635', 'country' => 'br'])
        ->assertOk()
        ->assertJsonPath('data.phone', '5518981529635')
        ->assertJsonPath('data.country', 'BR')
        ->assertJsonPath('data.whatsapp_valid', null)
        ->assertJsonPath('data.status', 'qualified');

    $this->postJson("/api/leads/{$lead->id}/whatsapp", ['text' => 'Oi Ana'])->assertStatus(202);

    Queue::assertPushed(SendWhatsAppJob::class, fn ($job) => $job->leadId === $lead->id);
    Event::assertNotDispatched(LeadStatusChanged::class);
});

test('telefone de outro lead do projeto é recusado com 422 sem mexer no lead; o novo número passa a deduplicar', function () {
    Queue::fake();
    $user = User::factory()->create();
    $icp = apiIcp($user);
    $icp->update(['criteria' => [...$icp->criteria, 'countries' => ['BR', 'PT']]]);
    Sanctum::actingAs($user, ['leads:create', 'leads:write']);
    $id = $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '5511987654321', 'country' => 'BR'])->json('data.id');
    $other = Lead::factory()->for($icp)->create(['phone' => '5521912345678']);
    apiLead(User::factory()->create(), ['phone' => '5531999998888']); // another user's lead does not block the number

    $this->patchJson("/api/leads/{$id}", ['phone' => '5521912345678', 'status' => 'discarded'])
        ->assertJsonValidationErrors(['phone' => "Lead #{$other->id} of this project already has this phone."]);
    expect(Lead::find($id))->phone->toBe('5511987654321')->status->toBe(LeadStatus::New);

    // Without country in the request, the lead's own country reads the national number.
    $this->patchJson("/api/leads/{$id}", ['phone' => '(31) 99999-8888'])->assertOk()->assertJsonPath('data.phone', '5531999998888');

    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '5531999998888'])->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson('/api/leads', ['icp_id' => $icp->id, 'phone' => '5511987654321'])->assertCreated();
});
