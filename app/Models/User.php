<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use App\Support\AcademicYear;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'nrp',
        'name',
        'email',
        'password',
        'role',
        'class_name',
        'admission_year',
        'first_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'first_login_at' => 'datetime',
            'admission_year' => 'integer',
            'password' => 'hashed',
        ];
    }

    public function getClassLabelAttribute(): string
    {
        $name = trim((string) $this->class_name);

        return $name === '' ? '-' : $name.($this->admission_year_label !== null ? ' '.$this->admission_year_label : '');
    }

    public function getAdmissionYearLabelAttribute(): ?string
    {
        return AcademicYear::label($this->admission_year);
    }

    public function attempts()
    {
        return $this->hasMany(Attempt::class);
    }
}
