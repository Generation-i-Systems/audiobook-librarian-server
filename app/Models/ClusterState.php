<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $server_id
 * @property string|null $last_hlc
 */
class ClusterState extends Model
{
    protected $table = 'cluster_state';

    protected $fillable = ['server_id', 'last_hlc'];
}
