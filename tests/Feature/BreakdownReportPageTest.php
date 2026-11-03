<?php

namespace Tests\Feature;

use App\Filament\Pages\BreakdownReportPage;
use App\Models\User;
use App\Services\Bds\BreakdownReportService;
use Livewire\Livewire;
use Tests\TestCase;

class BreakdownReportPageTest extends TestCase
{
    public function test_breakdown_search_filters_results_and_reset_clears_the_report(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));

        $this->partialMock(BreakdownReportService::class)
            ->shouldReceive('getReportsByDateRange')
            ->once()
            ->with('2026-10-22', '2026-10-22')
            ->andReturn(collect([
                (object) [
                    'date' => '2026-10-22',
                    'event_start' => '2026-10-22 13:55:45',
                    'event_unit' => 'Press',
                    'event_number' => '1001',
                    'event_stop' => '2026-10-22 13:56:45',
                    'duration' => '00:01:00',
                    'eng_description' => 'Needle match event description',
                    'ind_description' => 'Deskripsi event needle',
                    'applicable_unit' => 1,
                    'unit_name' => 'Transfer Unit',
                    'assembly_group' => 'Press',
                ],
                (object) [
                    'date' => '2026-10-22',
                    'event_start' => '2026-10-22 14:55:45',
                    'event_unit' => 'Feeder',
                    'event_number' => '1002',
                    'event_stop' => '2026-10-22 14:56:45',
                    'duration' => '00:01:00',
                    'eng_description' => 'Other breakdown record',
                    'ind_description' => 'Catatan breakdown lain',
                    'applicable_unit' => 3,
                    'unit_name' => 'Feeder Unit',
                    'assembly_group' => 'Feeder',
                ],
            ]));

        Livewire::test(BreakdownReportPage::class)
            ->assertSee('Apply filters')
            ->assertSee('Search')
            ->assertSee('Reset')
            ->set('tempStartDate', '2026-10-22')
            ->set('tempEndDate', '2026-10-22')
            ->set('tempSearch', 'needle')
            ->call('applyFilter')
            ->assertSet('search', 'needle')
            ->assertSee('Deskripsi event needle')
            ->assertDontSee('Other breakdown record')
            ->call('resetFilters')
            ->assertSet('search', '')
            ->assertSet('isFiltered', false)
            ->assertSet('startDate', null)
            ->assertSet('endDate', null);
    }
}
