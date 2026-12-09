<?php

namespace App\Ai\Tools\Concerns;

use Modules\Doctor\Models\Doctor;

/**
 * Lets a doctor tool take either the doctor's ULID or a name to match, so a
 * client without the ULID (e.g. Claude over MCP) can still ask by name.
 */
trait ResolvesDoctor
{
    /**
     * @return Doctor|string the doctor, or a JSON error to return as-is
     */
    protected function resolveDoctor(?string $doctorId, ?string $doctorName): Doctor|string
    {
        if (filled($doctorId)) {
            return Doctor::find($doctorId) ?? $this->error('لم يتم العثور على الطبيب.');
        }

        if (blank($doctorName)) {
            return $this->error('حدد الطبيب عبر doctor_id أو doctor_name.');
        }

        $matches = Doctor::query()
            ->where('name', 'like', '%'.trim($doctorName).'%')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit(6)
            ->get(['id', 'name', 'is_active']);

        if ($matches->count() === 1) {
            return Doctor::findOrFail($matches->first()->id);
        }

        if ($matches->isEmpty()) {
            return $this->error('لا يوجد طبيب بهذا الاسم.');
        }

        return $this->json([
            'error' => 'يوجد أكثر من طبيب بهذا الاسم. حدد doctor_id.',
            'candidates' => $matches->map(fn (Doctor $doctor): array => [
                'doctor_id' => $doctor->id,
                'name' => $doctor->name,
            ])->all(),
        ]);
    }
}
