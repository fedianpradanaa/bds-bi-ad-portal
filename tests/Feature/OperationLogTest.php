<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OperationLogImportException;
use App\Services\OperationLogImportService;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OperationLogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $permissionMigration = require database_path('migrations/2026_09_01_045811_create_permission_tables.php');
        $permissionMigration->up();
        $migration = require database_path('migrations/2026_10_30_095223_create_operation_logs_table.php');
        $migration->up();
    }

    public function test_operation_log_page_requires_authentication(): void
    {
        $this->get(route('operation-logs.index'))
            ->assertRedirect('/login');

        $this->get(route('operation-logs.export-excel'))
            ->assertRedirect('/login');
    }

    public function test_operation_log_short_url_redirects_to_the_filament_page(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));

        $this->get(route('operation-logs.index'))
            ->assertRedirect(route('filament.admin.pages.operation-logs'));
    }

    public function test_operation_log_page_hides_results_and_exports_until_a_filter_is_applied(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog('2026-10-22 13:55:45.151', 'WARN', 'ConveyorOrderTask', 'Existing operation log');

        $this->get(route('filament.admin.pages.operation-logs'))
            ->assertOk()
            ->assertSee('No Report Displayed Yet')
            ->assertSee('Loading operation logs')
            ->assertSee('Apply filters')
            ->assertDontSee('System operation records')
            ->assertDontSee('Existing operation log')
            ->assertDontSee('Export Excel')
            ->assertDontSee('Export PDF');
    }

    public function test_authenticated_users_can_filter_and_view_operation_logs(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog('2026-10-22 13:55:45.151', 'WARN', 'ConveyorOrderTask', 'No intermediate point found');
        $this->insertLog('2026-10-22 13:55:46.731', 'INFO', 'MhsContext', 'Handled message');

        $this->get(route('filament.admin.pages.operation-logs', [
            'start_date' => '2026-10-22',
            'end_date' => '2026-10-22',
            'level' => 'WARN',
            'q' => 'intermediate',
        ]))
            ->assertOk()
            ->assertSee('No intermediate point found')
            ->assertDontSee('Handled message')
            ->assertDontSee('ConveyorOrderTask')
            ->assertDontSee('MhsContext')
            ->assertSee('13:55:45.151')
            ->assertSee('BDS Operation Log')
            ->assertSee('Apply filters')
            ->assertSee('Export PDF')
            ->assertSee('Export Excel')
            ->assertDontSee('Upload Log');
    }

    public function test_search_filter_without_dates_displays_matching_operation_logs(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog('2026-10-22 13:55:45.151', 'INFO', 'MhsContext', 'Search-only matching log');

        $this->get(route('filament.admin.pages.operation-logs', ['q' => 'Search-only']))
            ->assertOk()
            ->assertSee('Search-only matching log')
            ->assertDontSee('No Report Displayed Yet')
            ->assertSee('Export Excel')
            ->assertSee('Export PDF');
    }

    public function test_log_list_pagination_preserves_filters_and_uses_readable_controls(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        for ($index = 0; $index < 51; $index++) {
            $this->insertLog(
                '2026-10-22 13:55:45.151',
                'INFO',
                'MhsContext',
                'Pagination record '.$index
            );
        }

        $this->get(route('filament.admin.pages.operation-logs', ['level' => 'INFO']))
            ->assertOk()
            ->assertSee('Showing 1–50')
            ->assertSee('of 51')
            ->assertSee('Next')
            ->assertSee('level=INFO', false);
    }

    public function test_import_command_service_parses_millisecond_timestamp_and_multiline_details(): void
    {
        $contents = implode("\n", [
            '2026-10-22 13:55:45,151 [FlowCtrlCyclicTriggers] WARN Mhs.FlowControl.Tasks.ConveyorOrderTask @ StartTechnicalOrder : No intermediate point found',
            '    additional detail line',
        ]);
        $file = UploadedFile::fake()->createWithContent('sample.log', $contents)->mimeType('text/plain');

        $result = app(OperationLogImportService::class)->import($file->getPathname());

        $this->assertSame(['inserted' => 1, 'skipped' => 0], $result);
        $this->assertDatabaseCount('operation_logs', 1);
        $this->assertDatabaseHas('operation_logs', [
            'timestamp' => '2026-10-22 13:55:45.151',
            'thread_source' => 'FlowCtrlCyclicTriggers',
            'log_level' => 'WARN',
            'component_modul' => 'Mhs.FlowControl.Tasks.ConveyorOrderTask',
            'message_detail' => "Mhs.FlowControl.Tasks.ConveyorOrderTask @ StartTechnicalOrder : No intermediate point found\n    additional detail line",
        ]);
    }

    public function test_import_accepts_fatal_level_with_numeric_thread_source(): void
    {
        $contents = '2026-10-27 20:26:27,589 [ 29] FATAL FactoryWare.Data.GenericDataRepository @ LogMethodProcessTime : ExecuteDatabaseAction processed in [81] ms. Database action [Command id search range: [<9246] or [>9678].]';
        $file = UploadedFile::fake()->createWithContent('fatal.log', $contents)->mimeType('text/plain');

        $result = app(OperationLogImportService::class)->import($file->getPathname());

        $this->assertSame(['inserted' => 1, 'skipped' => 0], $result);
        $this->assertDatabaseHas('operation_logs', [
            'timestamp' => '2026-10-27 20:26:27.589',
            'thread_source' => '29',
            'log_level' => 'FATAL',
            'component_modul' => 'FactoryWare.Data.GenericDataRepository',
            'message_detail' => 'FactoryWare.Data.GenericDataRepository @ LogMethodProcessTime : ExecuteDatabaseAction processed in [81] ms. Database action [Command id search range: [<9246] or [>9678].]',
        ]);
    }

    public function test_import_command_processes_rotated_log_files(): void
    {
        $directory = storage_path('framework/testing/operation-logs-'.uniqid());
        File::ensureDirectoryExists($directory);

        try {
            file_put_contents(
                $directory.DIRECTORY_SEPARATOR.'Mhs.BI.Jakarta.BDS.Core_Data.log.1',
                '2026-10-22 13:55:45,151 [Default MQ] INFO MhsContext @ Rotated : Imported from rotated log'
            );
            file_put_contents(
                $directory.DIRECTORY_SEPARATOR.'ignored.log.backup',
                'This file should not be imported'
            );

            $this->artisan('bds:import-operation-logs', ['path' => $directory])
                ->assertExitCode(0);

            $this->assertDatabaseCount('operation_logs', 1);
            $this->assertDatabaseHas('operation_logs', [
                'message_detail' => 'MhsContext @ Rotated : Imported from rotated log',
            ]);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_export_download_returns_filtered_logs_as_pdf_attachment(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));
        $this->insertLog('2026-10-22 13:55:45.151', 'ERROR', 'MhsContext', 'Transport unit not found');

        $response = $this->get(route('operation-logs.export-pdf', [
            'start_date' => '2026-10-22',
            'end_date' => '2026-10-22',
        ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString(
            'attachment; filename="bds-operation-logs-',
            $response->headers->get('Content-Disposition')
        );
        $this->assertStringContainsString(strtoupper(bin2hex('BDS - OPERATION LOG')), $response->getContent());
        $this->assertStringNotContainsString(strtoupper(bin2hex('Banknote Processing System')), $response->getContent());
        $this->assertStringNotContainsString(strtoupper(bin2hex('BDS SYSTEM - OPERATION LOG')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Requested timeframe:')), $response->getContent());
        $this->assertStringContainsString('0.90 0.91 0.92 rg 36 410 770 21 re f', $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Transport unit not found')), $response->getContent());
        $this->assertStringNotContainsString(strtoupper(bin2hex('Default MQ')), $response->getContent());
        $this->assertStringNotContainsString(strtoupper(bin2hex('MhsContext')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Test Operator')), $response->getContent());
        $this->assertStringContainsString('/Subtype /Image', $response->getContent());
        $this->assertStringContainsString('/DCTDecode', $response->getContent());
    }

    public function test_export_endpoints_reject_unfiltered_operation_logs(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));

        $this->get(route('operation-logs.export-pdf'))->assertStatus(422);
        $this->get(route('operation-logs.export-excel'))->assertStatus(422);
    }

    public function test_export_excel_download_contains_only_filtered_operation_logs(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));
        $this->insertLog('2026-10-22 13:55:45.151', 'ERROR', 'MhsContext', 'Matched & exported log');
        $this->insertLog('2026-10-23 13:55:45.151', 'INFO', 'OtherModule', 'This log must be filtered out');

        $response = $this->get(route('operation-logs.export-excel', [
            'start_date' => '2026-10-22',
            'end_date' => '2026-10-22',
            'level' => 'ERROR',
            'q' => 'Matched',
        ]))
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            );

        $this->assertStringContainsString(
            'attachment; filename=BDS-Operation-Log-',
            $response->headers->get('Content-Disposition')
        );

        $xlsxPath = $response->baseResponse->getFile()->getPathname();
        $archive = new \ZipArchive;
        $opened = $archive->open($xlsxPath);

        try {
            $this->assertSame(true, $opened);

            $workbook = $archive->getFromName('xl/workbook.xml');
            $worksheet = $archive->getFromName('xl/worksheets/sheet1.xml');

            $this->assertIsString($workbook);
            $this->assertIsString($worksheet);
            $this->assertStringContainsString('name="Operation Log"', $workbook);
            $this->assertStringContainsString('Period: 2026-10-22 to 2026-10-22', $worksheet);
            $this->assertStringContainsString('No', $worksheet);
            $this->assertStringContainsString('Timestamp', $worksheet);
            $this->assertStringContainsString('Level', $worksheet);
            $this->assertStringContainsString('Message details', $worksheet);
            $this->assertStringContainsString('Matched &amp; exported log', $worksheet);
            $this->assertStringNotContainsString('This log must be filtered out', $worksheet);
            $this->assertStringNotContainsString('Thread / Source', $worksheet);
            $this->assertStringNotContainsString('Component / Module', $worksheet);
        } finally {
            if ($opened === true) {
                $archive->close();
            }
            if (is_file($xlsxPath)) {
                unlink($xlsxPath);
            }
        }
    }

    public function test_import_rejects_an_invalid_timestamp_without_partial_import(): void
    {
        $contents = implode("\n", [
            '2026-10-22 13:55:45,151 [Default MQ] INFO MhsContext @ Valid : This row must roll back',
            '2026-13-22 13:55:46,731 [Default MQ] INFO MhsContext @ Invalid : Invalid month',
        ]);
        $file = UploadedFile::fake()->createWithContent('invalid.log', $contents)->mimeType('text/plain');

        try {
            app(OperationLogImportService::class)->import($file->getPathname());
            $this->fail('Invalid timestamps must reject the entire log import.');
        } catch (OperationLogImportException) {
            $this->assertDatabaseCount('operation_logs', 0);
        }

    }

    private function insertLog(string $timestamp, string $level, string $component, string $detail): void
    {
        DB::table('operation_logs')->insert([
            'timestamp' => $timestamp,
            'thread_source' => 'Default MQ',
            'log_level' => $level,
            'component_modul' => $component,
            'message_detail' => $detail,
            'created_at' => now()->format('Y-m-d H:i:s'),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
