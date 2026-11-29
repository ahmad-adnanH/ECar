<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'rating'     => $this->rating,
            'comment'    => $this->comment,
            'created_at' => $this->created_at->toDateTimeString(),
            'user'       => [
                'id'   => $this->user->id,
                'name' => $this->user->full_name ?? $this->user->name,
            ],
            'station'    => [
                'id'   => $this->station->id,
                'name' => $this->station->name,
            ],
        ];
    }
}
