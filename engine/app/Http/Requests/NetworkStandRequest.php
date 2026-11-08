<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\FahrplanTyp;
use App\Models\SchedulePeriod;
use Illuminate\Validation\Rule;

/**
 * Filter der netzweiten Versionsstände: Periode, Fahrplantyp und optional das Verkehrsmittel.
 *
 * Das Verkehrsmittel faltet mit, nicht nur die Zählung: Die Pflege läuft in Stufen, erst die
 * Straßenbahn (KURSE §2 K7). Ein Versionswechsel einer Buslinie soll den Tram-Stand nicht
 * zerschneiden.
 */
final class NetworkStandRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'period' => ['required', 'integer', 'exists:schedule_periods,id'],
            'day_type' => ['required', Rule::enum(FahrplanTyp::class)],
            'mode' => ['nullable', 'string', 'in:tram,bus'],
        ];
    }

    public function period(): SchedulePeriod
    {
        return SchedulePeriod::query()->findOrFail($this->integer('period'));
    }

    public function dayType(): FahrplanTyp
    {
        return FahrplanTyp::from((string) $this->query('day_type'));
    }

    public function mode(): ?string
    {
        $wert = $this->query('mode');

        return is_string($wert) && $wert !== '' ? $wert : null;
    }
}
