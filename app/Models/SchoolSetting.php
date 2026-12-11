<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SchoolSetting extends Model
{
    protected $primaryKey = 'school_id';

    public $incrementing = false;

    protected $fillable = ['timezone', 'currency', 'office_email', 'office_phone', 'office_address'];
}
