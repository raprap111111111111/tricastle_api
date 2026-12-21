<?php

namespace App\Http\Resources\v1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApplicantTattooResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sizeValue = $this->size instanceof \BackedEnum
            ? $this->size->value
            : (is_string($this->size) ? $this->size : null);

        $sizeLabel = is_object($this->size) && method_exists($this->size, 'label')
            ? $this->size->label()
            : ($sizeValue ? ucfirst(strtolower($sizeValue)) : null);

        $locationValue = $this->location instanceof \BackedEnum
            ? $this->location->value
            : $this->location;

        return [
            'id'           => $this->id,
            'applicant_id' => $this->applicant_id,

            'applicant'    => $this->whenLoaded('applicant', function () {
                return [
                    'id'   => $this->applicant->id,
                    'name' => $this->applicant->name ?? null,
                ];
            }),

            'location'      => $locationValue,
            'body_location' => $locationValue,
            'size'          => $sizeValue,
            'size_label'    => $sizeLabel,
            'description'   => $this->description,

            'photo_path'   => $this->photo_path,
            'photo_url'    => $this->photo_url,

            'is_visible'   => (bool) $this->is_visible,

            'created_at'   => $this->created_at?->toIso8601String(),
            'updated_at'   => $this->updated_at?->toIso8601String(),
        ];
    }
}