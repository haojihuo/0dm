<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string|null $key
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string $color
 * @property array<string, mixed> $schema
 * @property array<string, mixed> $settings
 * @property int $question_count
 * @property int $use_count
 * @property int $creator_id
 */
class SurveyTemplate extends Model
{
    protected $guarded = [];

    protected $casts = [
        'schema' => 'array',
        'settings' => 'array',
    ];

    public function isBuiltin(): bool
    {
        return $this->company_id === 0;
    }
}
