<?php

namespace Tests\Feature;

use App\Enums\PropertyType;
use App\Enums\UnitStatus;
use App\Models\Property;
use App\Models\PropertySetting;
use App\Models\PropertyUtility;
use App\Models\Subscription;
use App\Models\Unit;
use App\Services\PropertySetupService;
use Illuminate\Validation\ValidationException;

/**
 * PropertySetupService holds the writes the signup wizard used to keep inside
 * Filament (LandlordSetup) so the /m "Add property" screen ends in the very same
 * rows. The wizard's own behaviour is pinned by LandlordSetupWizardTest and
 * AddPropertyTest; these pin the one-shot create() the phone uses.
 */
class PropertySetupServiceTest extends MobileTestCase
{
    public function test_create_makes_the_property_its_settings_utilities_and_rooms_together(): void
    {
        $landlord = $this->landlord();
        $this->actingAs($landlord);

        $property = app(PropertySetupService::class)->create(
            ['name' => '  Riverside  ', 'property_type' => PropertyType::RoomRental->value, 'city' => 'Phnom Penh', 'district' => '', 'currency' => 'KHR'],
            ['Electricity' => '800', 'Water' => ''],
            ['floors' => 2, 'per_floor' => 3, 'price' => 150000],
        );

        $this->assertSame('Riverside', $property->name);
        $this->assertSame($landlord->id, $property->landlord_id);
        $this->assertSame(PropertyType::RoomRental, $property->property_type);
        $this->assertNull($property->district);
        $this->assertSame('KHR', PropertySetting::where('property_id', $property->id)->value('currency'));

        $utilities = PropertyUtility::where('property_id', $property->id)->pluck('rate', 'name');
        $this->assertEquals(800, $utilities['Electricity']);
        $this->assertEquals(0, $utilities['Water']);

        $rooms = Unit::where('property_id', $property->id)->orderBy('room_number')->get();
        $this->assertSame(['101', '102', '103', '201', '202', '203'], $rooms->pluck('room_number')->all());
        $this->assertSame(['KHR'], $rooms->pluck('rent_currency')->unique()->values()->all());
        $this->assertEquals(150000, $rooms->first()->rent_amount);
    }

    /**
     * A landlord who just registered (or adds a property) must be able to bill straight away: the
     * settings row used to get only the currency, so monthly billing and invoice-on-move-in fell
     * back to their column defaults (off) and /m2 said "Monthly billing is disabled".
     */
    public function test_a_new_property_starts_with_billing_and_invoice_on_move_in_on(): void
    {
        $this->actingAs($this->landlord());

        $property = app(PropertySetupService::class)->create(['name' => 'Fresh', 'property_type' => 1, 'currency' => 'KHR']);
        $setting = PropertySetting::where('property_id', $property->id)->sole();

        $this->assertTrue($setting->monthly_billing_enabled);
        $this->assertTrue($setting->create_invoice_on_move_in);
        $this->assertSame('KHR', $setting->currency);
    }

    /** Re-saving an existing property's currency must not switch its billing back on. */
    public function test_changing_currency_keeps_an_existing_billing_choice(): void
    {
        $this->actingAs($this->landlord());

        $property = app(PropertySetupService::class)->create(['name' => 'Kept', 'property_type' => 1, 'currency' => 'USD']);
        PropertySetting::where('property_id', $property->id)->update(['monthly_billing_enabled' => false]);

        app(PropertySetupService::class)->syncCurrency($property, 'KHR');

        $this->assertFalse(PropertySetting::where('property_id', $property->id)->sole()->monthly_billing_enabled);
    }

    public function test_create_without_rooms_makes_no_rooms(): void
    {
        $this->actingAs($this->landlord());

        $property = app(PropertySetupService::class)->create(['name' => 'Empty', 'property_type' => 1, 'currency' => 'USD']);

        $this->assertSame(0, Unit::where('property_id', $property->id)->count());
        $this->assertSame(2, PropertyUtility::where('property_id', $property->id)->count());
    }

    /** All or nothing: a room limit hit halfway leaves no half-made property behind. */
    public function test_a_room_limit_rolls_the_whole_property_back(): void
    {
        $landlord = $this->landlord();
        Subscription::withoutGlobalScopes()->where('landlord_id', $landlord->id)->update(['max_units' => 3]);
        $this->actingAs($landlord);

        try {
            app(PropertySetupService::class)->create(
                ['name' => 'Too big', 'property_type' => 1, 'currency' => 'USD'],
                [],
                ['floors' => 2, 'per_floor' => 2, 'price' => 100],
            );
            $this->fail('The room limit was not enforced.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('subscription', $e->errors());
        }

        $this->assertDatabaseMissing('properties', ['name' => 'Too big']);
        $this->assertSame(0, Unit::count());
    }

    public function test_the_property_limit_is_enforced(): void
    {
        $landlord = $this->landlord();
        $this->property($landlord, 'Only one');
        Subscription::withoutGlobalScopes()->where('landlord_id', $landlord->id)->update(['max_properties' => 1]);
        $this->actingAs($landlord);

        $this->expectException(ValidationException::class);

        app(PropertySetupService::class)->create(['name' => 'Second', 'property_type' => 1, 'currency' => 'USD']);
    }

    public function test_room_grid_keeps_ids_and_hand_set_prices(): void
    {
        $first = PropertySetupService::roomGrid(1, 2, 100);
        $this->assertSame(['101', '102'], array_column($first, 'number'));

        $first[0]['id'] = 7;
        $first[1]['price'] = 140; // changed by hand

        $again = PropertySetupService::roomGrid(1, 3, 120, $first);

        $this->assertSame(7, $again[0]['id']);
        $this->assertEquals(120, $again[0]['price']);
        $this->assertEquals(140, $again[1]['price']);
        $this->assertNull($again[2]['id']);
    }

    public function test_save_rooms_never_deletes_a_room_that_had_a_tenancy(): void
    {
        $landlord = $this->landlord();
        $property = $this->property($landlord);
        $rented = $this->rental($landlord, $property, 'A-1', 'Dara')->unit;
        $this->actingAs($landlord);

        app(PropertySetupService::class)->saveRooms($property, [['number' => '101', 'floor' => '1', 'price' => 90]]);

        $this->assertNotNull(Unit::find($rented->id));
        $this->assertDatabaseHas('units', ['property_id' => $property->id, 'room_number' => '101']);
        $this->assertInstanceOf(Property::class, $property->fresh());
    }

    /**
     * A whole house is let as ONE unit, so it bills ONE invoice a month. Whatever
     * floors × rooms the form sent collapses to a single unit at the entered rent,
     * and a second unit can never be added behind it.
     */
    public function test_a_whole_house_gets_exactly_one_unit_and_refuses_a_second(): void
    {
        $landlord = $this->landlord();
        $this->actingAs($landlord);

        $property = app(PropertySetupService::class)->create(
            ['name' => 'Lake House', 'property_type' => PropertyType::House->value, 'currency' => 'USD'],
            [],
            ['floors' => 2, 'per_floor' => 3, 'price' => 900],
        );

        $units = Unit::where('property_id', $property->id)->get();
        $this->assertCount(1, $units);
        $this->assertSame('Lake House', $units->first()->room_number);
        $this->assertSame('House', $units->first()->room_type);
        $this->assertEquals(900, $units->first()->rent_amount);

        $this->expectException(ValidationException::class);
        Unit::create([
            'property_id' => $property->id, 'landlord_id' => $landlord->id, 'room_number' => '2',
            'rent_amount' => 1, 'rent_currency' => 'USD', 'status' => UnitStatus::Available,
        ]);
    }

    public function test_a_property_with_several_rooms_cannot_become_a_whole_house(): void
    {
        $landlord = $this->landlord();
        $this->actingAs($landlord);

        $property = app(PropertySetupService::class)->create(
            ['name' => 'Block', 'property_type' => PropertyType::RoomRental->value, 'currency' => 'USD'],
            [],
            ['floors' => 1, 'per_floor' => 3, 'price' => 100],
        );

        $this->expectException(ValidationException::class);
        $property->update(['property_type' => PropertyType::House]);
    }

    public function test_filters_offer_only_whole_house_and_room_rental(): void
    {
        $this->assertSame(
            [PropertyType::RoomRental->value, PropertyType::House->value],
            array_keys(PropertyType::offeredOptions()),
        );
    }

    /**
     * The add-property screen lists Electricity and Water but lets the landlord drop
     * one: a utility they remove is never created (not created-then-deleted), so a
     * property with no water bill doesn't carry a $0 Water line.
     */
    public function test_create_makes_only_the_utilities_the_landlord_kept(): void
    {
        $landlord = $this->landlord();
        $this->actingAs($landlord);

        $property = app(PropertySetupService::class)->create(
            ['name' => 'Dry Block', 'property_type' => PropertyType::RoomRental->value, 'currency' => 'USD'],
            ['Electricity' => '1500'],
        );

        $utilities = PropertyUtility::where('property_id', $property->id)->pluck('rate', 'name');
        $this->assertSame(['Electricity'], $utilities->keys()->all());
        $this->assertEquals(1500, $utilities['Electricity']);

        $none = app(PropertySetupService::class)->create(
            ['name' => 'No Meters', 'property_type' => PropertyType::RoomRental->value, 'currency' => 'USD'],
            [],
        );
        $this->assertSame(0, PropertyUtility::where('property_id', $none->id)->count());
    }

    /**
     * A whole house with no rooms step (rooms switched off, or switched to the type
     * later) must still get its one unit — otherwise there is nothing to rent out or
     * invoice.
     */
    public function test_a_whole_house_always_has_its_unit_even_without_a_rooms_step(): void
    {
        $landlord = $this->landlord();
        $this->actingAs($landlord);

        $house = app(PropertySetupService::class)->create(
            ['name' => 'Bare House', 'property_type' => PropertyType::House->value, 'currency' => 'USD'],
            [],
            null,
        );

        $this->assertSame(1, Unit::where('property_id', $house->id)->count());

        // A room-rental property switched to Whole house (no rooms yet) gets its unit too.
        $block = app(PropertySetupService::class)->create(
            ['name' => 'Empty Block', 'property_type' => PropertyType::RoomRental->value, 'currency' => 'USD'],
            [],
            null,
        );
        $this->assertSame(0, Unit::where('property_id', $block->id)->count());

        $block->update(['property_type' => PropertyType::House]);
        app(PropertySetupService::class)->ensureWholeHouseUnit($block);
        $this->assertSame(1, Unit::where('property_id', $block->id)->count());
    }
}
