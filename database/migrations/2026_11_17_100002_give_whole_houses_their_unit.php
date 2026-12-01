<?php

use App\Enums\PropertyType;
use App\Models\Property;
use App\Services\PropertySetupService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * A whole house is let as ONE unit, but houses added before that rule could be
 * saved with no unit at all — nothing to put a tenant or an invoice on. Give each
 * such house its one unit (rent 0, the owner sets it on the room). A house over its
 * plan's unit limit is skipped and logged rather than failing the whole migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Property::withoutGlobalScopes()
            ->where('property_type', PropertyType::House->value)
            ->whereDoesntHave('units', fn ($q) => $q->withoutGlobalScopes())
            ->each(function (Property $property): void {
                try {
                    app(PropertySetupService::class)->ensureWholeHouseUnit($property);
                } catch (Throwable $e) {
                    Log::warning("Whole house {$property->id} left without a unit: {$e->getMessage()}");
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: a unit with no tenancy is harmless.
    }
};
