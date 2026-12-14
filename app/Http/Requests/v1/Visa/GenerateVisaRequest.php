<?php

namespace App\Http\Requests\v1\Visa;

use Illuminate\Foundation\Http\FormRequest;

class GenerateVisaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'port_of_entry'        => ['nullable', 'string', 'max:100'],
            'arrival_date'         => ['nullable', 'string', 'max:50'],
            'format'               => ['nullable', 'string', 'in:docx,pdf'], // <-- Added this
            'gender'               => ['nullable', 'string', 'max:20'],
            'address'              => ['nullable', 'string', 'max:255'],
            'contact_number'       => ['nullable', 'string', 'max:50'],

            'coe_number'           => ['nullable', 'string', 'max:50'],
            'purpose_of_visit'     => ['nullable', 'string', 'max:150'],
            'length_of_stay'       => ['nullable', 'string', 'max:50'],
            'airline_name'         => ['nullable', 'string', 'max:100'],
            'hotel_name'           => ['nullable', 'string', 'max:150'],
            'hotel_tel'            => ['nullable', 'string', 'max:50'],
            'hotel_address'        => ['nullable', 'string', 'max:255'],
            'application_date'     => ['nullable', 'string', 'max:50'],

            'guarantor_name'       => ['nullable', 'string', 'max:150'],
            'guarantor_tel'        => ['nullable', 'string', 'max:50'],
            'guarantor_address'    => ['nullable', 'string', 'max:255'],
            'crime_convicted'      => ['nullable', 'boolean'],
            'imprisoned_one_year'  => ['nullable', 'boolean'],
            'deported_from_japan'  => ['nullable', 'boolean'],
            'drug_violation'       => ['nullable', 'boolean'],
            'prostitution_engaged' => ['nullable', 'boolean'],
            'human_trafficking'    => ['nullable', 'boolean'],
            'crime_details'        => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(function ($value) {
            return is_string($value) ? trim($value) : $value;
        }, $this->all()));
    }
}