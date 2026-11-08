<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ein netzweiter Versionsstand samt offener Zahl gesamt und je Haltestelle.
 *
 * @property-read array<string, mixed> $resource
 */
final class NetworkStandResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'index' => $this->resource['index'],
            'valid_from' => $this->resource['valid_from'],
            'valid_to' => $this->resource['valid_to'],
            'ranges' => $this->resource['ranges'],
            'line_version_ids' => $this->resource['line_version_ids'],
            'line_count' => $this->resource['line_count'],
            'open' => $this->resource['open'],
            'stop_groups' => $this->resource['stop_groups'],
        ];
    }
}
