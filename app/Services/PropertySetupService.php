<?php

namespace App\Services;

use App\Enums\BillingType;
use App\Enums\PropertyType;
use App\Enums\UnitStatus;
use App\Models\Property;
use App\Models\PropertySetting;
use App\Models\PropertyUtility;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creating a property and its first utilities and rooms — the writes behind the
 * signup wizard (Filament\Pages\LandlordSetup, and AddProperty which extends it)
 * and the /m "Add property" screen (Livewire\Mobile\AddProperty).
 *
 * The wizard saves one step at a time (saveProperty → saveUtilities →
 * saveRooms); the phone screen does all three in one go through create(). Both
 * end in the same rows, so a property added on a phone is indistinguishable from
 * one added on a desktop.
 *
 * Subscription caps are not checked here: Property and Unit enforce them in
 * their own creating hooks, which throw a ValidationException keyed
 * `subscription` — inside create()'s transaction that rolls the whole property
 * back.
 */
class PropertySetupService
{
    /**
     * Whether this user may add a property of their own: landlords and their
     * managers with the create permission. Platform staff have no landlord of
     * their own — a property made by them would have no owner (landlord_id is
     * auto-filled from the signed-in landlord) — so they add properties for a
     * chosen landlord in the admin panel instead.
     */
    public static function canAdd(?User $user): bool
    {
        return $user !== null
            && $user->effectiveLandlordId() !== null
            && $user->can('create', Property::class);
    }

    /** @return list<string> the currencies a property can bill in */
    public static function currencies(): array
    {
        return ['USD', 'KHR'];
    }

    /**
     * A property's own columns from a form row — trimmed, blank address parts
     * stored as null.
     *
     * @param  array{name: string, property_type: int|string, address_line?: ?string, city?: ?string, district?: ?string, commune?: ?string, village?: ?string}  $row
     */
    public static function propertyAttributes(array $row): array
    {
        $optional = fn (string $key): ?string => filled($row[$key] ?? null) ? trim((string) $row[$key]) : null;

        return [
            'name' => trim((string) $row['name']),
            'property_type' => PropertyType::from((int) $row['property_type']),
            'address_line' => $optional('address_line'),
            'city' => $optional('city'),
            'district' => $optional('district'),
            'commune' => $optional('commune'),
            'village' => $optional('village'),
        ];
    }

    /**
     * Create (or, given $existing, update) a property from a form row, set its
     * currency and give a new one the default utilities.
     *
     * @param  array{name: string, property_type: int|string, currency: string}  $row
     */
    public function saveProperty(array $row, ?Property $existing = null, bool $seedUtilities = true): Property
    {
        return DB::transaction(function () use ($row, $existing, $seedUtilities): Property {
            $attributes = static::propertyAttributes($row);

            if ($existing) {
                $existing->update($attributes);
                $property = $existing;
            } else {
                $property = Property::create($attributes);
            }

            $this->syncCurrency($property, $row['currency']);
            if ($seedUtilities) {
                app(DefaultPropertyUtilitiesService::class)->seed($property);
            }

            // The wizard saves rooms later and fills in the rent; this just guarantees the one unit exists.
            if ($seedUtilities) {
                $this->ensureWholeHouseUnit($property);
            }

            return $property;
        });
    }

    /** Set the property's currency; while it has no tenancy yet, carry it to its utilities and rooms too. */
    public function syncCurrency(Property $property, string $currency): void
    {
        $setting = PropertySetting::query()->firstOrNew(['property_id' => $property->id]);

        // A new property starts from the same defaults as its settings screen (billing and
        // invoice-on-move-in on); without this the row got only the currency and every switch
        // fell back to its column default (off).
        if (! $setting->exists) {
            $setting->fill(PropertySettingsService::DEFAULTS);
        }

        $changed = $setting->currency !== $currency;
        $setting->currency = $currency;
        $setting->save();

        if ($changed && ! $property->rentals()->exists()) {
            PropertyUtility::query()->where('property_id', $property->id)->update(['currency' => $currency]);
            Unit::query()->where('property_id', $property->id)->update(['rent_currency' => $currency]);
        }
    }

    /**
     * Make the property's utilities exactly $rows: matched by id are updated,
     * new ones created, the rest deleted.
     *
     * @param  list<array{id?: ?int, name: string, billing_type: int|string, unit_of_measure: string, rate: mixed}>  $rows
     */
    public function saveUtilities(int $propertyId, array $rows): void
    {
        DB::transaction(function () use ($propertyId, $rows): void {
            $keptIds = [];

            foreach ($rows as $row) {
                $attributes = [
                    'name' => trim($row['name']),
                    'billing_type' => BillingType::from((int) $row['billing_type']),
                    'unit_of_measure' => trim($row['unit_of_measure']),
                    'rate' => $row['rate'],
                    'is_active' => true,
                ];

                $utility = filled($row['id'] ?? null)
                    ? PropertyUtility::query()->where('property_id', $propertyId)->find($row['id'])
                    : null;

                if ($utility) {
                    $utility->update($attributes);
                } else {
                    $utility = PropertyUtility::create($attributes + ['property_id' => $propertyId]);
                }

                $keptIds[] = $utility->id;
            }

            PropertyUtility::query()
                ->where('property_id', $propertyId)
                ->whereNotIn('id', $keptIds)
                ->get()
                ->each->delete();
        });
    }

    /**
     * Add utilities to a property without touching the ones it has (unlike
     * saveUtilities(), which makes the list exactly $rows). A name the property
     * already has is skipped rather than doubled.
     *
     * @param  list<array{name: string, billing_type: int|string, unit_of_measure: string, rate: mixed}>  $rows
     */
    public function addUtilities(Property $property, array $rows): void
    {
        $have = $property->propertyUtilities()->withTrashed()->pluck('name')->map(fn ($n) => mb_strtolower($n))->all();

        foreach ($rows as $row) {
            $name = trim((string) $row['name']);

            if ($name === '' || in_array(mb_strtolower($name), $have, true)) {
                continue;
            }

            PropertyUtility::create([
                'property_id' => $property->id,
                'landlord_id' => $property->landlord_id,
                'name' => $name,
                'billing_type' => BillingType::from((int) $row['billing_type']),
                'unit_of_measure' => trim((string) $row['unit_of_measure']),
                'rate' => filled($row['rate'] ?? null) ? $row['rate'] : 0,
                'is_active' => true,
            ]);

            $have[] = mb_strtolower($name);
        }
    }

    /**
     * A floors × rooms-per-floor grid at one price (101, 102 · 201 …). Rooms of
     * $current keep their id and any price changed by hand.
     *
     * @param  list<array{id?: ?int, number: string, floor?: string, floor_default?: mixed, price: mixed}>  $current
     * @return list<array{id: ?int, number: string, floor: string, floor_default: ?float, price: float}>
     */
    public static function roomGrid(int $floors, int $perFloor, mixed $price, array $current = []): array
    {
        $floorRows = [];
        for ($floor = 1; $floor <= $floors; $floor++) {
            $floorRows[] = ['floor' => $floor, 'rooms' => $perFloor, 'default_price' => $price];
        }

        $idsByNumber = collect($current)->filter(fn ($row) => filled($row['id'] ?? null))->pluck('id', 'number');

        return array_map(
            fn (array $row) => ['id' => $idsByNumber[$row['number']] ?? null] + $row,
            RoomGridService::build(['numbering' => 'floor_seq', 'floors' => $floorRows], $current),
        );
    }

    /**
     * Make the property's rooms exactly $grid: matched by id are updated, new
     * ones created, and rooms left out deleted — unless they ever had a tenancy.
     *
     * @param  list<array{id?: ?int, number: string, floor?: ?string, price: mixed}>  $grid
     * @return array<int, int> the saved room's id for each grid index
     */
    public function saveRooms(Property $property, array $grid): array
    {
        if ($property->isWholeHouse()) {
            $grid = $this->wholeHouseGrid($property, $grid);
        }

        return DB::transaction(function () use ($property, $grid): array {
            $currency = Money::normalize(PropertySetting::query()->where('property_id', $property->id)->value('currency'));
            $ids = [];

            foreach ($grid as $index => $row) {
                $fields = [
                    'room_number' => trim((string) $row['number']),
                    'floor_number' => filled($row['floor'] ?? null) ? (string) $row['floor'] : null,
                    'rent_amount' => $row['price'],
                    'rent_currency' => $currency,
                ];

                $unit = filled($row['id'] ?? null)
                    ? Unit::query()->where('property_id', $property->id)->find($row['id'])
                    : null;

                if ($unit) {
                    $unit->update($fields);
                } else {
                    $unit = Unit::create($fields + [
                        'property_id' => $property->id,
                        'landlord_id' => $property->landlord_id,
                        'room_type' => $property->isWholeHouse() ? 'House' : 'Room',
                        'status' => UnitStatus::Available,
                    ]);
                }

                $ids[$index] = $unit->id;
            }

            Unit::query()
                ->where('property_id', $property->id)
                ->whereNotIn('id', $ids)
                ->whereDoesntHave('rentals')
                ->get()
                ->each->delete();

            return $ids;
        });
    }

    /**
     * A whole house must never be left without its one unit — a property with no
     * room has nothing to put a tenant or an invoice on. Makes it (rent 0, to be set
     * on the room) when missing; does nothing for other kinds or when a unit exists.
     */
    public function ensureWholeHouseUnit(Property $property): void
    {
        if (! $property->isWholeHouse() || Unit::query()->where('property_id', $property->id)->exists()) {
            return;
        }

        $this->saveRooms($property, [['id' => null, 'number' => '', 'floor' => null, 'price' => 0]]);
    }

    /**
     * A whole house is one unit: whatever grid came in collapses to a single row at
     * the first row's price, reusing the house's existing unit (and its number) when
     * it has one, otherwise numbered after the property. One unit means one tenancy
     * and one invoice a month.
     *
     * @param  list<array<string, mixed>>  $grid
     * @return list<array{id: ?int, number: string, floor: ?string, price: mixed}>
     */
    protected function wholeHouseGrid(Property $property, array $grid): array
    {
        $existing = Unit::query()->where('property_id', $property->id)->orderBy('id')->first();

        return [[
            'id' => $existing?->id,
            'number' => $existing?->room_number ?? Str::limit(trim((string) $property->name), 50, ''),
            'floor' => null,
            'price' => $grid[array_key_first($grid)]['price'] ?? 0,
        ]];
    }

    /**
     * Everything at once (the /m screen): the property, its currency, the
     * default utilities at the given prices, and — when $rooms is given — a
     * floors × rooms-per-floor grid at one price, or a ready room list (generated,
     * then edited on screen). All or nothing: a plan limit hit by the rooms
     * leaves no half-made property behind.
     *
     * @param  array{name: string, property_type: int|string, currency: string}  $details
     * @param  ?array<string, mixed>  $utilityRates  the default utilities to create, name (e.g. "Electricity") => price (blank stays 0); a name left out is not created, null creates them all
     * @param  ?array{floors?: int, per_floor?: int, price?: mixed, grid?: list<array{number: string, floor?: ?string, price: mixed}>}  $rooms
     * @param  list<array{name: string, billing_type: int|string, unit_of_measure: string, rate: mixed}>  $extraUtilities  utilities beyond the starter two (Internet, Trash, a custom one …), made with the property
     */
    public function create(array $details, ?array $utilityRates = null, ?array $rooms = null, array $extraUtilities = []): Property
    {
        return DB::transaction(function () use ($details, $utilityRates, $rooms, $extraUtilities): Property {
            $property = $this->saveProperty($details, null, seedUtilities: false);

            app(DefaultPropertyUtilitiesService::class)->seed(
                $property,
                $utilityRates === null ? null : array_keys($utilityRates),
                $utilityRates ?? [],
            );

            $this->addUtilities($property, $extraUtilities);

            if ($rooms !== null) {
                $this->saveRooms($property, array_values($rooms['grid'] ?? static::roomGrid((int) $rooms['floors'], (int) $rooms['per_floor'], $rooms['price'])));
            }

            $this->ensureWholeHouseUnit($property);

            return $property;
        });
    }
}
