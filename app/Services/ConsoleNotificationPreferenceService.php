<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\ConsoleNotificationPreference;
use App\Models\Seller;
use App\Models\SellerStaff;

class ConsoleNotificationPreferenceService
{
    private const KINDS = [
        'order_new' => ['types' => ['order_new'], 'permissions' => ['orders.manage', 'orders.take']],
        'order_cancelled' => ['types' => ['order_cancelled'], 'permissions' => ['orders.manage', 'orders.take']],
        'payment_submitted' => ['types' => ['payment_submitted'], 'permissions' => ['payments.confirm'], 'nexf' => true],
        'return_requested' => ['types' => ['return_requested', 'exchange_requested'], 'permissions' => ['returns.manage']],
        'support_new' => ['types' => ['support_new'], 'permissions' => ['support.reply']],
        'support_reply' => ['types' => ['support_reply'], 'permissions' => ['support.reply']],
        'escalated' => ['types' => ['escalated'], 'permissions' => ['returns.manage', 'support.reply']],
        'review_pending' => ['types' => ['review_pending', 'question_pending'], 'permissions' => ['reviews.moderate', 'questions.moderate']],
        'restock_low' => ['types' => ['restock_low'], 'permissions' => ['inventory.adjust']],
        'out_of_stock' => ['types' => ['out_of_stock'], 'permissions' => ['inventory.adjust']],
        'payout_requested' => ['types' => ['payout_requested', 'withdraw_requested'], 'permissions' => ['withdrawals.settle'], 'nexf' => true],
    ];

    public function kindForType(string $type): ?string
    {
        foreach (self::KINDS as $kind => $definition) if (in_array($type, $definition['types'], true)) return $kind;
        return null;
    }

    public function knownTypes(): array { return collect(self::KINDS)->pluck('types')->flatten()->unique()->values()->all(); }

    public function actorType(object $actor): string
    {
        return $actor instanceof SellerStaff ? 'seller_staff' : ($actor instanceof Seller ? 'seller' : 'admin');
    }

    public function canUse(object $actor, string $kind): bool
    {
        $definition = self::KINDS[$kind] ?? null;
        if (! $definition || (! $actor instanceof Admin && ! $actor instanceof Seller && ! $actor instanceof SellerStaff)) return false;
        if (($definition['nexf'] ?? false) && ! $actor instanceof Admin) return false;
        foreach ($definition['permissions'] as $permission) if ($actor->hasPermission($permission)) return true;
        return false;
    }

    public function preferences(object $actor): array
    {
        $rows = ConsoleNotificationPreference::query()
            ->where('actor_type', $this->actorType($actor))->where('actor_id', $actor->id)->get()->keyBy('kind');
        $result = [];
        foreach (array_keys(self::KINDS) as $kind) {
            if (! $this->canUse($actor, $kind)) continue;
            $row = $rows->get($kind);
            $result[$kind] = ['email' => $row?->email ?? $this->defaultEmail($actor, $kind), 'bell' => $row?->bell ?? $this->defaultBell($actor, $kind)];
        }
        return $result;
    }

    public function save(object $actor, array $preferences): array
    {
        // A submitted kind may change only one switch. Persist the other one with
        // its current (or default) value instead of accidentally using the DB
        // column default for a newly-created preference row.
        $current = $this->preferences($actor);
        foreach ($preferences as $kind => $values) {
            if (! array_key_exists($kind, self::KINDS) || ! $this->canUse($actor, $kind)) abort(422, 'This notification setting is not available for your account.');
            ConsoleNotificationPreference::updateOrCreate(
                ['actor_type' => $this->actorType($actor), 'actor_id' => $actor->id, 'kind' => $kind],
                [
                    'email' => array_key_exists('email', $values) ? $values['email'] : $current[$kind]['email'],
                    'bell' => array_key_exists('bell', $values) ? $values['bell'] : $current[$kind]['bell'],
                ],
            );
        }
        return $this->preferences($actor);
    }

    public function emailEnabled(object $actor, string $typeOrKind): bool
    {
        $kind = array_key_exists($typeOrKind, self::KINDS) ? $typeOrKind : $this->kindForType($typeOrKind);
        return $kind !== null && (bool) ($this->preferences($actor)[$kind]['email'] ?? false);
    }

    public function bellEnabled(object $actor, string $type): bool
    {
        $kind = $this->kindForType($type);
        return $kind === null || (bool) ($this->preferences($actor)[$kind]['bell'] ?? false);
    }

    public function visibleBellTypes(object $actor): array
    {
        return collect($this->preferences($actor))->filter(fn ($value) => $value['bell'])->keys()
            ->flatMap(fn ($kind) => self::KINDS[$kind]['types'])->values()->all();
    }

    private function defaultEmail(object $actor, string $kind): bool
    {
        return $kind === 'order_new' && ($actor instanceof Admin || $actor instanceof Seller);
    }

    private function defaultBell(object $actor, string $kind): bool
    {
        return ! ($kind === 'order_new' && $actor instanceof Admin);
    }
}
