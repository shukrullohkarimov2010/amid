<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\RolePermissionCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Категория витрины, которой ограничено право роли.
 *
 * @property int $id
 * @property string $role_name
 * @property string $permission
 * @property string $category
 */
final class RolePermissionCategory extends Model
{
    /** @use HasFactory<RolePermissionCategoryFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['role_name', 'permission', 'category'];
}
