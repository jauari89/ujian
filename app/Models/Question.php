<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    protected $fillable = [
        'exam_id',
        'class_name',
        'week',
        'question_type',
        'level',
        'question_text',
        'image_url',
        'option_a',
        'option_b',
        'option_c',
        'option_d',
        'option_e',
        'correct_option',
        'correct_options',
        'explanation',
    ];

    protected $hidden = ['correct_option', 'correct_options'];

    protected function casts(): array
    {
        return [
            'week' => 'integer',
            'correct_options' => 'array',
        ];
    }

    /** @return list<string> */
    public function trueFalseOptionKeys(): array
    {
        return array_values(array_filter(['a', 'b', 'c', 'd'],
            fn (string $key) => trim((string) $this->{'option_'.$key}) !== ''));
    }

    /** @return list<string> */
    public function multipleChoiceOptionKeys(): array
    {
        return array_values(array_filter(['a', 'b', 'c', 'd', 'e'],
            fn (string $key) => trim((string) $this->{'option_'.$key}) !== ''));
    }

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function packages()
    {
        return $this->belongsToMany(ExamPackage::class, 'exam_package_question')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    public function attemptAnswers()
    {
        return $this->hasMany(AttemptAnswer::class);
    }
}
