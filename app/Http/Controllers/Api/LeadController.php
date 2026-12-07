<?php

namespace App\Http\Controllers\Api;

use App\Actions\Leads\ChangeLeadStatus;
use App\Actions\WhatsApp\QueueFirstContact;
use App\Domains\Leads\LeadUpserter;
use App\Domains\LeadSources\Data\LeadDTO;
use App\Domains\Outbound\WhatsAppTemplate;
use App\Domains\WhatsApp\PhoneNumbers;
use App\Enums\IntegrationProvider;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadResource;
use App\Jobs\EnrichLeadJob;
use App\Models\Icp;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Leads of the token's user's projects, for CRMs and bots. */
class LeadController extends Controller
{
    /** Latest updated first; updated_since lets a client sync only what changed. */
    public function index(Request $request): AnonymousResourceCollection
    {
        // ?status=qualified,contacted and ?status[]=qualified both work.
        if (is_string($request->query('status'))) {
            $request->merge(['status' => array_values(array_filter(explode(',', $request->query('status'))))]);
        }

        $request->validate([
            'per_page' => ['integer', 'between:1,100'],
            'project_id' => ['integer'],
            'icp_id' => ['integer'],
            'status' => ['array'],
            'status.*' => [Rule::enum(LeadStatus::class)],
            'min_score' => ['integer', 'between:0,100'],
            'updated_since' => ['date'],
        ]);

        $leads = $this->query($request)
            ->when($request->filled('project_id'), fn (Builder $q) => $q->where('project_id', $request->integer('project_id')))
            ->when($request->filled('icp_id'), fn (Builder $q) => $q->inIcp($request->integer('icp_id')))
            ->when($request->filled('status'), fn (Builder $q) => $q->whereIn('status', (array) $request->input('status')))
            ->when($request->filled('min_score'), fn (Builder $q) => $q->where('score', '>=', $request->integer('min_score')))
            ->when($request->filled('updated_since'), fn (Builder $q) => $q->where('updated_at', '>=', Carbon::parse((string) $request->string('updated_since'))))
            ->with(LeadResource::WITH)
            ->latest('updated_at')
            ->latest('id')
            ->paginate($request->integer('per_page', 25));

        return LeadResource::collection($leads);
    }

    /**
     * Creates a lead the searches did not find (a signup, a form, a bot) in one of the user's ICPs.
     * A lead of the same project with the same cnpj, domain, phone or email is merged instead
     * (200, not 201). Enrichment and scoring run as for found leads. whatsapp_text also queues the
     * first WhatsApp message, paced like POST leads/{id}/whatsapp; its outcome comes in "whatsapp".
     */
    public function store(Request $request, LeadUpserter $upserter, QueueFirstContact $queue): LeadResource
    {
        $user = $request->user();

        $data = $request->validate([
            'icp_id' => ['required', 'integer', Rule::exists('icps', 'id')->where(fn ($q) => $q->whereIn('project_id', $user->projects()->select('id')))],
            'name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[\d\s().-]{8,32}$/', 'required_without_all:email,domain,cnpj', 'required_with:whatsapp_text'],
            'email' => ['nullable', 'email', 'max:255'],
            'domain' => ['nullable', 'string', 'max:255'],
            'cnpj' => ['nullable', 'string', 'max:18'],
            'country' => ['nullable', 'string', 'size:2'],
            'city' => ['nullable', 'string', 'max:255'],
            'external_id' => ['nullable', 'string', 'max:191'],
            'whatsapp_text' => ['nullable', 'string', 'max:2000'],
        ]);

        $text = trim((string) ($data['whatsapp_text'] ?? ''));

        // Checked before saving, so a bot that cannot send does not leave a lead behind.
        if ($text !== '' && ! $user->hasIntegration(IntegrationProvider::Evolution)) {
            throw ValidationException::withMessages(['whatsapp_text' => __('WhatsApp is not connected. Pair your phone in Settings > Integrations.')]);
        }

        $lead = $upserter->upsert(Icp::findOrFail($request->integer('icp_id')), new LeadDTO(
            driver: 'api',
            externalId: $data['external_id'] ?? (string) Str::uuid(),
            name: $data['name'] ?? null,
            companyName: $data['company_name'] ?? null,
            domain: $data['domain'] ?? null,
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            country: $data['country'] ?? '',
            city: $data['city'] ?? null,
            cnpj: $data['cnpj'] ?? null,
            rawPayload: Arr::except($data, 'whatsapp_text'),
        ));

        EnrichLeadJob::dispatch($lead->id);

        $whatsapp = $text !== '' ? $this->firstContact($lead, $data['phone'], $text, $queue) : null;

        return (new LeadResource($lead->refresh()->load(LeadResource::WITH)))->additional(['whatsapp' => $whatsapp]);
    }

    public function show(Request $request, int $lead): LeadResource
    {
        return new LeadResource($this->find($request, $lead));
    }

    /** Changes the status; contacted, discarded and the others fire the same webhooks as the app. */
    public function update(Request $request, int $lead, ChangeLeadStatus $change): LeadResource
    {
        $model = $this->find($request, $lead);
        $data = $request->validate(['status' => ['required', Rule::enum(LeadStatus::class)]]);

        $change($model, LeadStatus::from($data['status']));

        return new LeadResource($model->refresh()->load(LeadResource::WITH));
    }

    /**
     * Queues the first WhatsApp message, paced like the app (gap, hourly and daily caps,
     * business hours). Without text, the project's template is used.
     */
    public function whatsapp(Request $request, int $lead, QueueFirstContact $queue): JsonResponse
    {
        // The page eager load trims the project; sending needs its template and owner.
        $model = $this->find($request, $lead)->load('project.user');
        $data = $request->validate(['text' => ['nullable', 'string', 'max:2000']]);

        $text = filled($data['text'] ?? null)
            ? trim($data['text'])
            : WhatsAppTemplate::render($model->project->whatsapp_template, $model);

        try {
            $at = $queue($model, $text);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['text' => $e->getMessage()]);
        }

        return response()->json(['status' => 'scheduled', 'scheduled_for' => $at->toIso8601String()], 202);
    }

    /** @return array{status: 'scheduled', scheduled_for: string}|array{status: 'refused', error: string} */
    private function firstContact(Lead $lead, string $phone, string $text, QueueFirstContact $queue): array
    {
        // A merge by email, domain or cnpj keeps the lead's own phone: never write to a number the bot did not ask for.
        if (array_intersect(PhoneNumbers::variants($phone), PhoneNumbers::variants((string) $lead->phone)) === []) {
            return ['status' => 'refused', 'error' => __('This contact is already a lead with another phone (:phone). Nothing was sent.', ['phone' => $lead->phone])];
        }

        try {
            return ['status' => 'scheduled', 'scheduled_for' => $queue($lead->load('project.user'), $text)->toIso8601String()];
        } catch (RuntimeException $e) {
            return ['status' => 'refused', 'error' => $e->getMessage()];
        }
    }

    /** @return Builder<Lead> */
    private function query(Request $request): Builder
    {
        return Lead::query()->whereHas('project', fn (Builder $q) => $q->where('user_id', $request->user()->id));
    }

    private function find(Request $request, int $id): Lead
    {
        return $this->query($request)->with(LeadResource::WITH)->findOrFail($id);
    }
}
