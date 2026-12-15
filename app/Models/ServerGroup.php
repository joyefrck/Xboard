<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\ServerGroup
 *
 * @property int $id
 * @property string $name 分组名
 * @property int $created_at
 * @property int $updated_at
 * @property-read int $server_count 服务器数量
 */
class ServerGroup extends Model
{
    protected $table = 'v2_server_group';
    protected $dateFormat = 'U';
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'group_id', 'id');
    }

    public function serverQuery(): Builder
    {
        // Existing node JSON may contain either "12" or 12. Match both exactly.
        return Server::where(fn (Builder $query) => $query
            ->whereJsonContains('group_ids', (string) $this->id)
            ->orWhereJsonContains('group_ids', (int) $this->id));
    }

    public function servers()
    {
        return $this->serverQuery()->get();
    }

    /**
     * 获取服务器数量
     */
    protected function serverCount(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value ?? $this->serverQuery()->count(),
        );
    }
}
