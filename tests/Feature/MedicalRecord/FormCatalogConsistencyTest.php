<?php

namespace Tests\Feature\MedicalRecord;

use Database\Seeders\RolesPermissionsSeeder;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Tests\TestCase;

/**
 * Guards the form catalog: every section points to a seeded, translated
 * permission; workflow predecessors exist and never form a cycle; unique forms
 * are never repeatable.
 */
class FormCatalogConsistencyTest extends TestCase
{
    public function test_catalog_lists_every_official_form_once(): void
    {
        $codes = collect(FormCatalog::all())->map->code;

        $this->assertCount(27, $codes);
        $this->assertSame($codes->unique()->count(), $codes->count());
        $this->assertContains('NIC-INDEX.01', $codes);
        $this->assertContains('NIC-MR-FM-27', $codes);
    }

    public function test_every_section_permission_is_seeded_and_translated(): void
    {
        $arLabels = trans('permissions.labels', [], 'ar');
        $enLabels = trans('permissions.labels', [], 'en');

        foreach (FormCatalog::all() as $form) {
            foreach ($form->sections as $section) {
                $this->assertContains($section->permission, RolesPermissionsSeeder::PERMISSIONS, "{$form->code}.{$section->key}");
                $this->assertArrayHasKey($section->permission, $arLabels);
                $this->assertArrayHasKey($section->permission, $enLabels);
                $this->assertNotEmpty($section->responsibilities, "{$form->code}.{$section->key} has no responsibility");
            }
        }
    }

    public function test_workflow_predecessors_exist_and_are_acyclic(): void
    {
        $sections = [];
        foreach (FormCatalog::all() as $form) {
            foreach ($form->sections as $section) {
                $sections[$section->ref($form->code)] = $section->predecessor;
            }
        }

        foreach ($sections as $ref => $predecessor) {
            if ($predecessor === null || $predecessor === FormCatalog::ADMISSION) {
                continue;
            }

            $this->assertArrayHasKey($predecessor, $sections, "{$ref} → unknown predecessor {$predecessor}");

            $seen = [$ref];
            $cursor = $predecessor;
            while ($cursor !== null && $cursor !== FormCatalog::ADMISSION) {
                $this->assertNotContains($cursor, $seen, "Workflow cycle through {$ref}");
                $seen[] = $cursor;
                $cursor = $sections[$cursor];
            }
        }
    }

    public function test_unique_and_repeatable_forms_are_declared_consistently(): void
    {
        $this->assertTrue(FormCatalog::find('NIC-MR-FM-06')->repeatable);
        $this->assertFalse(FormCatalog::find('NIC-MR-FM-04')->repeatable);
        $this->assertFalse(FormCatalog::find('NIC-MR-FM-18')->repeatable);
    }
}
