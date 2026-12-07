<?php

namespace App\Actions\Leads;

use App\Domains\Leads\LeadUpserter;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Corrects a lead's phone by hand (API). The dedup hash follows the new number and the WhatsApp
 * check made on the old one is cleared. A number another lead of the project already has is
 * refused: both would be the same contact, and the nightly merge would join them.
 */
class ChangeLeadPhone
{
    /**
     * @param  string  $phone  digits with the country code (PhoneNumbers::international)
     * @return bool false when the lead already had that phone
     *
     * @throws RuntimeException with a message for the user when another lead has the number
     */
    public function __invoke(Lead $lead, string $phone): bool
    {
        if ($lead->phone === $phone) {
            return false;
        }

        $hash = LeadUpserter::hash(['cnpj' => $lead->cnpj, 'domain' => $lead->domain, 'phone' => $phone, 'email' => $lead->email]);

        $other = Lead::query()
            ->where('project_id', $lead->project_id)
            ->whereKeyNot($lead->id)
            ->where(fn (Builder $q) => $q->where('phone', $phone)->orWhere('dedup_hash', $hash))
            ->value('id');

        if ($other !== null) {
            throw new RuntimeException(__('Lead #:id of this project already has this phone.', ['id' => $other]));
        }

        $lead->update(['phone' => $phone, 'dedup_hash' => $hash, 'whatsapp_valid' => null]);

        return true;
    }
}
