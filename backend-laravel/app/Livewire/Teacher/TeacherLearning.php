<?php

namespace App\Livewire\Teacher;

use App\Services\TeacherPortal\TeacherLearningOutcomeService;
use App\Services\TeacherPortal\TeacherPortalDataService;

class TeacherLearning extends TeacherPortalComponent
{
    public array $localCpForms = [];

    public array $localTpForms = [];

    public array $localEditForms = [];

    public ?string $editingLocalCpId = null;

    public ?string $editingLocalOutcomeId = null;

    public array $tpForms = [];

    public array $atpForms = [];

    public function createLocalMulokCpAnchor(string $assignmentId): void
    {
        $this->validate([
            "localCpForms.{$assignmentId}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "localCpForms.{$assignmentId}.title" => ['required', 'string', 'max:255'],
            "localCpForms.{$assignmentId}.description" => ['required', 'string', 'min:20', 'max:12000'],
        ]);

        $form = $this->localCpForms[$assignmentId];
        app(\App\Services\TeacherPortal\LocalMulokCurriculumService::class)->createCpAnchor(
            $assignmentId,
            $form['code'],
            $form['title'],
            $form['description']
        );

        unset($this->localCpForms[$assignmentId]);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'CP Induk Mulok lokal berhasil disimpan. CP nasional tidak diubah.']);
    }

    public function createLocalMulokTp(string $assignmentId, string $parentCpId): void
    {
        $this->validate([
            "localTpForms.{$parentCpId}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "localTpForms.{$parentCpId}.title" => ['required', 'string', 'max:255'],
            "localTpForms.{$parentCpId}.description" => ['required', 'string', 'min:20', 'max:12000'],
        ]);

        $form = $this->localTpForms[$parentCpId];
        app(\App\Services\TeacherPortal\LocalMulokCurriculumService::class)->createTp(
            $assignmentId,
            $parentCpId,
            $form['code'],
            $form['title'],
            $form['description']
        );

        unset($this->localTpForms[$parentCpId]);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'TP Mulok berhasil disimpan sebagai draft.']);
    }

    public function startEditLocalCpAnchor(string $cpId, string $code, string $title, string $description): void
    {
        $this->localEditForms[$cpId] = compact('code', 'title', 'description');
        $this->editingLocalCpId = $cpId;
    }

    public function startEditLocalOutcome(string $outcomeId, string $code, string $title, string $description, ?int $sequenceNumber = null): void
    {
        $this->localEditForms[$outcomeId] = [
            'code' => $code, 'title' => $title, 'description' => $description,
            'sequence_number' => $sequenceNumber,
        ];
        $this->editingLocalOutcomeId = $outcomeId;
    }

    public function editLocalCpAnchor(string $assignmentId, string $cpId): void
    {
        $key = "localEditForms.{$cpId}";
        $this->validate([
            "{$key}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "{$key}.title" => ['required', 'string', 'max:255'],
            "{$key}.description" => ['required', 'string', 'min:20', 'max:12000'],
        ]);
        $form = $this->localEditForms[$cpId];
        app(\\App\\Services\\TeacherPortal\\LocalMulokCurriculumService::class)->editCpAnchor(
            $assignmentId, $cpId, $form['code'], $form['title'], $form['description']
        );
        unset($this->localEditForms[$cpId]);
        $this->editingLocalCpId = null;
        $this->dispatch('notify', ['type' => 'success', 'message' => 'CP lokal berhasil diperbarui.']);
    }

    public function editLocalOutcome(string $assignmentId, string $outcomeId): void
    {
        $key = "localEditForms.{$outcomeId}";
        $this->validate([
            "{$key}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "{$key}.title" => ['required', 'string', 'max:255'],
            "{$key}.description" => ['required', 'string', 'min:20', 'max:12000'],
            "{$key}.sequence_number" => ['nullable', 'integer', 'min:1', 'max:999'],
        ]);
        $form = $this->localEditForms[$outcomeId];
        app(\\App\\Services\\TeacherPortal\\LocalMulokCurriculumService::class)->editOutcome(
            $assignmentId, $outcomeId, $form['code'], $form['title'], $form['description'],
            isset($form['sequence_number']) && $form['sequence_number'] !== '' ? (int) $form['sequence_number'] : null
        );
        unset($this->localEditForms[$outcomeId]);
        $this->editingLocalOutcomeId = null;
        $this->dispatch('notify', ['type' => 'success', 'message' => 'TP/ATP lokal berhasil diperbarui.']);
    }

    public function createTp(string $assignmentId): void
    {
        $this->validate([
            "tpForms.{$assignmentId}.parent_cp_id" => ['required', 'uuid'],
            "tpForms.{$assignmentId}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "tpForms.{$assignmentId}.title" => ['required', 'string', 'max:255'],
            "tpForms.{$assignmentId}.description" => ['required', 'string', 'min:20', 'max:12000'],
            "tpForms.{$assignmentId}.panca_cinta" => ['required', 'array', 'min:1'],
            "tpForms.{$assignmentId}.pm_principles" => ['required', 'array', 'min:1'],
            "tpForms.{$assignmentId}.pm_olah" => ['required', 'array', 'min:1'],
            "tpForms.{$assignmentId}.pm_framework" => ['nullable', 'array'],
            "tpForms.{$assignmentId}.graduate_dimensions" => ['required', 'array', 'min:1'],
        ]);

        $form = $this->tpForms[$assignmentId];

        app(TeacherLearningOutcomeService::class)->createTp(
            $assignmentId,
            $form['parent_cp_id'],
            $form['code'],
            $form['title'],
            $form['description'],
            $form['panca_cinta'],
            $form['pm_principles'],
            $form['pm_olah'],
            $form['pm_framework'] ?? [],
            $form['graduate_dimensions']
        );

        unset($this->tpForms[$assignmentId]);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Tujuan Pembelajaran berhasil disimpan sebagai draft.']);
    }

    public function createAtp(string $assignmentId, string $parentTpId): void
    {
        $this->validate([
            "atpForms.{$parentTpId}.code" => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            "atpForms.{$parentTpId}.title" => ['required', 'string', 'max:255'],
            "atpForms.{$parentTpId}.description" => ['required', 'string', 'min:20', 'max:12000'],
            "atpForms.{$parentTpId}.sequence_number" => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $form = $this->atpForms[$parentTpId];

        app(TeacherLearningOutcomeService::class)->createAtp(
            $assignmentId,
            $parentTpId,
            $form['code'],
            $form['title'],
            $form['description'],
            (int) $form['sequence_number']
        );

        unset($this->atpForms[$parentTpId]);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Alur Tujuan Pembelajaran berhasil disimpan sebagai draft.']);
    }

    public function publishOutcome(string $outcomeId): void
    {
        app(TeacherLearningOutcomeService::class)->publish($outcomeId);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'TP/ATP berhasil dipublikasikan untuk penugasan ini.']);
    }

    public function render()
    {
        $data = app(TeacherPortalDataService::class)->learning(auth()->user());

        return view('livewire.teacher.portal-learning', $data)
            ->layout('layouts.teacher');
    }
}
