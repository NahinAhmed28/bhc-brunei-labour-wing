<?php

namespace App\Services;

use App\Models\Token;
use App\Models\TokenActivity;
use App\TokenActivityEvent;
use Illuminate\Support\Collection;

class TokenTimelineService
{
    /** @return Collection<int, array<string, mixed>> */
    public static function forToken(Token $token, bool $portal = false): Collection
    {
        $token->loadMissing([
            'activities.actor', 'activities.actorAgency', 'activities.actorCompany',
            'activities.fromUser', 'activities.toUser', 'activities.toAgency', 'activities.toCompany', 'activities.feedback',
            'transferHistories.previousHolder', 'transferHistories.newHolder', 'transferHistories.transferredBy',
            'statusHistories.changedBy', 'deskHistories.previousDesk', 'deskHistories.newDesk', 'deskHistories.user',
        ]);
        $entries = collect();
        $linkedTransfers = $token->activities->pluck('changes.transfer_history_id')->filter()->all();
        $linkedStatuses = $token->activities->pluck('changes.status_history_id')->filter()->all();

        foreach ($token->activities as $activity) {
            if (! $portal && auth()->check() && ! auth()->user()->isAdmin()
                && in_array($activity->event, [TokenActivityEvent::FeedbackSent, TokenActivityEvent::Resubmitted, TokenActivityEvent::FeedbackResolved], true)) {
                $entries->push([
                    'key' => 'activity-'.$activity->id, 'at' => $activity->created_at, 'order' => 10, 'id' => $activity->id,
                    'title' => 'Under review at the High Commission', 'actor' => null, 'from' => null, 'to' => null,
                    'note' => null, 'fields' => [], 'documents' => [], 'round' => null,
                ]);

                continue;
            }
            $entries->push(self::activity($activity, $portal));
        }

        foreach ($token->transferHistories as $history) {
            if (in_array($history->id, $linkedTransfers, true)) {
                continue;
            }
            $entries->push([
                'key' => 'transfer-'.$history->id, 'at' => $history->transferred_at, 'order' => 20, 'id' => $history->id,
                'title' => $portal ? 'Under review at the High Commission' : 'File transferred',
                'actor' => $portal ? null : $history->transferredBy?->name,
                'from' => $portal ? null : ($history->previousHolder?->name ?? 'Unassigned'),
                'to' => $portal ? null : ($history->newHolder?->name ?? 'Unassigned'),
                'note' => $portal ? null : $history->remarks,
                'fields' => [], 'documents' => [], 'round' => null,
            ]);
        }

        foreach ($token->deskHistories as $history) {
            $entries->push([
                'key' => 'desk-'.$history->id, 'at' => $history->arrived_at, 'order' => 30, 'id' => $history->id,
                'title' => $portal ? 'Under review at the High Commission' : 'Desk transferred',
                'actor' => $portal ? null : $history->user?->name,
                'from' => $portal ? null : ($history->previousDesk?->name ?? 'Unassigned'),
                'to' => $portal ? null : $history->newDesk?->name,
                'note' => $portal ? null : $history->remarks,
                'fields' => [], 'documents' => [], 'round' => null,
            ]);
        }

        foreach ($token->statusHistories as $history) {
            if (in_array($history->id, $linkedStatuses, true)) {
                continue;
            }
            $isAccepted = $history->field === 'file_status' && $history->new_value === 'approved';
            $label = $history->field === 'boesl_status' ? 'Send to BOESL' : 'Token status';
            $format = $history->field === 'boesl_status' ? Token::boeslLabel(...) : Token::statusLabel(...);
            $entries->push([
                'key' => 'status-'.$history->id, 'at' => $history->created_at, 'order' => 40, 'id' => $history->id,
                'title' => $isAccepted ? 'Accepted by BHC (locked)' : $label.' changed',
                'actor' => $history->changedBy?->name ?? 'System',
                'from' => $format($history->previous_value), 'to' => $format($history->new_value),
                'note' => $portal ? null : $history->note,
                'fields' => [], 'documents' => [], 'round' => null,
            ]);
        }

        return $entries->sortBy([
            ['at', 'asc'], ['order', 'asc'], ['id', 'asc'],
        ])->values();
    }

    /** @return array<string, mixed> */
    private static function activity(TokenActivity $activity, bool $portal): array
    {
        $changes = $activity->changes ?? [];
        $fields = $changes['fields'] ?? [];
        $actor = $activity->actor?->name ?? 'System';
        $entity = $activity->actorAgency?->name ?? $activity->actorCompany?->name;
        if ($entity) {
            $actor .= ' ('.$entity.')';
        }
        $note = $activity->note;
        $from = $activity->fromUser?->name;
        $to = $activity->toUser?->name;
        if ($activity->event === TokenActivityEvent::FeedbackSent) {
            $to = collect([$activity->toAgency?->name, $activity->toCompany?->name])->filter()->implode(' / ');
        }
        if ($activity->event === TokenActivityEvent::Resubmitted && ! $activity->to_user_id) {
            $to = 'To receive queue';
        }
        if ($portal && $activity->event === TokenActivityEvent::FieldsUpdated) {
            $fields = array_values(array_filter($fields, fn (array $field): bool => array_key_exists($field['field'], TokenJourneyService::DEMAND_FIELDS)));
            if (! $activity->actor_agency_id && ! $activity->actor_company_id) {
                $note = null;
            }
        }

        return [
            'key' => 'activity-'.$activity->id, 'at' => $activity->created_at, 'order' => 10, 'id' => $activity->id,
            'title' => $activity->event->label(), 'actor' => $actor, 'from' => $from, 'to' => $to,
            'note' => $note, 'fields' => $fields, 'documents' => $changes['documents'] ?? [],
            'round' => $activity->feedback?->round,
            'status' => $changes['status'] ?? null,
        ];
    }
}
