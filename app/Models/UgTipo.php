<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipo de UG (Prefeitura, Câmara, Autarquia…), pré-criado pela migration. A `categoria` é a mesma do
 * `gestora_tipo.categoria` do GPE2.
 */
class UgTipo extends Model
{
    /** O tipo de uma UG nova e da que a importação não classificou. */
    public const PREFEITURA = 1;

    protected $table = 'ug_tipos';

    protected $fillable = ['nome', 'categoria'];

    public function ugs(): HasMany
    {
        return $this->hasMany(Ug::class, 'tipo_id');
    }
}
