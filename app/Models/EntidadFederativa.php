<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Entidad federativa (tabla ENTIDAD_FEDERATIVA): las 32 se cargan con
 * CatalogosInicialesSeeder. Desde el sistema solo se cambia su zona regional.
 * En las pantallas de zonas se muestra su nombre en zona (por ejemplo,
 * «Guadalajara» en lugar de «Jalisco»); los domicilios usan el oficial.
 */
class EntidadFederativa extends Model
{
    protected $table = 'entidad_federativa';

    protected $primaryKey = 'enfe_id_entidad_federativa';

    public $timestamps = false;

    /** Nombre en las pantallas de zonas: el de ANFECA, o el oficial si no tiene otro. */
    protected function nombreEnZona(): Attribute
    {
        return Attribute::get(fn () => $this->enfe_nombre_en_zona ?: $this->enfe_nombre);
    }

    /** Ordena por el nombre que se ve en las pantallas de zonas. */
    public function scopeOrdenadasEnZona(Builder $query): void
    {
        $query->orderByRaw('coalesce(enfe_nombre_en_zona, enfe_nombre)');
    }

    public function zona(): BelongsTo
    {
        return $this->belongsTo(ZonaRegional::class, 'enfe_id_zona_regional', 'zore_id_zona_regional');
    }
}
