<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    // Soft deletes: deleting a category moves it to the Trash page
    use HasFactory, SoftDeletes;

     // Mass assignable attributes
    protected $fillable = ['name', 'slug', 'image', 'description'];

    // Relationship: A category has many products
    public function products()
    {
        return $this->hasMany(Product::class);
    }
}