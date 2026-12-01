<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveEventRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:150'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-02', 'before_or_equal:9999-12-30'],
            'stop_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:9999-12-30'],
            'timezone' => ['required', 'timezone'],
            'giveaway_enabled' => ['required', 'boolean'],
        ];
    }
}
