<?php

namespace App\Models;

use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\EmploymentType;
use App\Enums\PeriodicityType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActiveScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;

class DeliverableTemplate extends Model
{
    use Auditable, HasActiveScope, HasFactory;

    protected $fillable = [
        'name',
        'description',
        'instructions',
        'completion_criteria',
        'reference_url',
        'is_mandatory',
        'is_intersemester',
        'periodicity_type',
        'allowed_evidence_types',
        'allowed_file_types',
        'max_files',
        'max_file_size_mb',
        'weight_percentage',
        'is_active',
        'created_by',
        'reviewer_sharing_mode',
    ];

    protected function casts(): array
    {
        return [
            'is_mandatory' => 'boolean',
            'is_intersemester' => 'boolean',
            'is_active' => 'boolean',
            'periodicity_type' => PeriodicityType::class,
            'allowed_evidence_types' => 'array',
            'allowed_file_types' => 'array',
        ];
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(Deliverable::class);
    }

    public function employmentRules(): HasMany
    {
        return $this->hasMany(DeliverableTemplateEmploymentRule::class);
    }

    /**
     * Prompt 4 (quién entrega), RF8: mismo criterio que
     * Deliverable::ruleFor() — Mandatory si no hay fila todavía.
     */
    public function ruleFor(EmploymentType $employmentType): DeliverableEmploymentRuleType
    {
        $rule = $this->relationLoaded('employmentRules')
            ? $this->employmentRules->firstWhere('employment_type', $employmentType->value)
            : $this->employmentRules()->where('employment_type', $employmentType->value)->first();

        return $rule?->rule ?? DeliverableEmploymentRuleType::Mandatory;
    }

    /**
     * Mismo criterio que Deliverable::syncEmploymentRules() — reemplaza
     * siempre el juego completo.
     *
     * @param  array<string, DeliverableEmploymentRuleType>  $rules
     */
    public function syncEmploymentRules(array $rules): void
    {
        $this->employmentRules()->delete();

        $now = now();

        $this->employmentRules()->insert(array_map(
            fn (string $type, DeliverableEmploymentRuleType $rule) => [
                'deliverable_template_id' => $this->id,
                'employment_type' => $type,
                'rule' => $rule->value,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            array_keys($rules),
            array_values($rules),
        ));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF9: solo una propuesta —
     * DeliverableForm::updatedTemplateId() la copia al pool del
     * entregable nuevo (reviewer_sharing_mode incluido) al elegir esta
     * plantilla, nunca al reparto por destinatario (los destinatarios
     * reales no existen todavía en ese punto del asistente).
     */
    public function reviewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'deliverable_template_reviewers');
    }

    /**
     * Reemplaza siempre el juego completo — mismo criterio que
     * syncEmploymentRules().
     *
     * @param  array<int>  $userIds
     */
    public function syncReviewers(array $userIds, ?string $sharingMode): void
    {
        $this->reviewers()->sync($userIds);
        $this->update(['reviewer_sharing_mode' => $userIds === [] ? null : $sharingMode]);
    }

    public function referenceFiles(): HasMany
    {
        return $this->hasMany(DeliverableReferenceFile::class);
    }

    /**
     * Mismo criterio que Deliverable::activeReferenceFiles() — nunca los
     * desactivados.
     */
    public function activeReferenceFiles(): HasMany
    {
        return $this->referenceFiles()->where('is_active', true);
    }

    /**
     * Punto 5: el archivo de referencia de la plantilla — en la
     * práctica, a lo único que TemplateForm permite subir (un solo
     * archivo, a diferencia de los hasta 3 de un Deliverable), pero el
     * modelo no impone ese límite aquí; lo hace la validación del
     * formulario.
     */
    public function attachReferenceFile(UploadedFile $file, User $actor): DeliverableReferenceFile
    {
        $storedPath = $file->store('deliverable-templates/'.$this->id, config('filesystems.attachments_disk'));

        $referenceFile = $this->referenceFiles()->create([
            'original_name' => $file->getClientOriginalName(),
            'stored_name' => basename($storedPath),
            'disk_path' => $storedPath,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => $actor->id,
        ]);

        AuditLog::record('deliverable_reference_file_attached', $this, [
            'file_name' => $referenceFile->original_name,
            'file_id' => $referenceFile->id,
        ]);

        return $referenceFile;
    }

    /**
     * "Quitar" nunca borra la fila ni el archivo físico — mismo
     * principio que Deliverable::removeReferenceFile().
     */
    public function removeReferenceFile(DeliverableReferenceFile $referenceFile, User $actor): void
    {
        $referenceFile->update(['is_active' => false]);

        AuditLog::record('deliverable_reference_file_removed', $this, [
            'file_name' => $referenceFile->original_name,
            'file_id' => $referenceFile->id,
        ]);
    }
}
