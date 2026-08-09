<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    /**
     * Deliberately narrow: only these three columns are ever mass
     * assignable, and only SystemSettingsService is allowed to write to
     * this model (see ALLOWED_KEYS there) — no controller or request data
     * is ever mass-assigned directly against this model.
     *
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'value',
        'is_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }
}
