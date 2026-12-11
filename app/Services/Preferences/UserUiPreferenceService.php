<?php

namespace App\Services\Preferences;

use App\Models\User;
use App\Models\UserUiPreference;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserUiPreferenceService
{
    public const MY_INVENTORY_COLUMNS = 'my_inventory.columns';

    public const MY_INVENTORY_COLLAPSED_SECTIONS = 'my_inventory.collapsed_sections';

    public const NAVIGATION_HIDDEN_ITEMS = 'navigation.hidden_items';

    public const NAVIGATION_GROUP_ORDER = 'navigation.group_order';

    public const NAVIGATION_WORKSPACE_MODE = 'navigation.workspace_mode';

    public const NAVIGATION_WORKSPACE_HIDDEN_ITEMS = 'navigation.workspace_hidden_items';

    public const NAVIGATION_WORKSPACE_GROUP_ORDER = 'navigation.workspace_group_order';

    public const INVENTORY_ALERTS = 'notifications.inventory_alerts';

    public const STOCK_ADJUSTMENTS_COLUMNS = 'stock_adjustments.columns';

    public const STOCK_REQUESTS_COLUMNS = 'stock_requests.columns';

    private const ALLOWED_KEYS = [
        self::MY_INVENTORY_COLUMNS,
        self::MY_INVENTORY_COLLAPSED_SECTIONS,
        self::NAVIGATION_HIDDEN_ITEMS,
        self::NAVIGATION_GROUP_ORDER,
        self::NAVIGATION_WORKSPACE_MODE,
        self::NAVIGATION_WORKSPACE_HIDDEN_ITEMS,
        self::NAVIGATION_WORKSPACE_GROUP_ORDER,
        self::INVENTORY_ALERTS,
        self::STOCK_ADJUSTMENTS_COLUMNS,
        self::STOCK_REQUESTS_COLUMNS,
    ];

    /** @return array<int, string> */
    public function get(User $user, string $key, array $default = []): array
    {
        $this->assertKey($key);
        $value = UserUiPreference::query()
            ->where('user_id', $user->id)
            ->where('preference_key', $key)
            ->first()?->preference_value;

        return is_array($value) ? $this->stringValues($value) : $default;
    }

    /** @param array<int, string> $keys @return array<string, array<int, string>> */
    public function getMany(User $user, array $keys): array
    {
        foreach ($keys as $key) {
            $this->assertKey($key);
        }

        // Absent/invalid values stay absent; a saved empty list is meaningful.
        return UserUiPreference::query()->where('user_id', $user->id)
            ->whereIn('preference_key', array_unique($keys))->get()
            ->filter(fn (UserUiPreference $preference): bool => is_array($preference->preference_value))
            ->mapWithKeys(fn (UserUiPreference $preference): array => [
                $preference->preference_key => $this->stringValues($preference->preference_value),
            ])->all();
    }

    /** @param array<int, string> $value */
    public function put(User $user, string $key, array $value): UserUiPreference
    {
        $this->assertKey($key);
        $value = $this->validatedValues($value);

        return DB::transaction(function () use ($user, $key, $value): UserUiPreference {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');

            $preference = UserUiPreference::query()
                ->where('user_id', $user->id)
                ->where('preference_key', $key)
                ->lockForUpdate()
                ->first() ?? new UserUiPreference([
                    'user_id' => $user->id,
                    'preference_key' => $key,
                ]);

            $preference->preference_value = $value;
            $preference->save();

            return $preference->refresh();
        });
    }

    public function forget(User $user, string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->assertKey($key);
        }

        UserUiPreference::query()
            ->where('user_id', $user->id)
            ->whereIn('preference_key', $keys)
            ->delete();
    }

    private function assertKey(string $key): void
    {
        if (! in_array($key, self::ALLOWED_KEYS, true)) {
            throw ValidationException::withMessages(['preference_key' => 'The UI preference key is invalid.']);
        }
    }

    /** @param array<int, mixed> $value @return array<int, string> */
    private function validatedValues(array $value): array
    {
        $normalized = $this->stringValues($value);
        if (count($normalized) !== count($value) || count($normalized) !== count(array_unique($normalized))) {
            throw ValidationException::withMessages(['preference_value' => 'UI preference values must be unique non-empty strings.']);
        }

        return $normalized;
    }

    /** @param array<int, mixed> $value @return array<int, string> */
    private function stringValues(array $value): array
    {
        return array_values(array_filter(
            $value,
            fn (mixed $item): bool => is_string($item) && $item !== '' && mb_strlen($item) <= 255,
        ));
    }
}
