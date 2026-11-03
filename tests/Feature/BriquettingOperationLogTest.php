<?php

namespace Tests\Feature;

use App\Filament\Pages\BdsReportPage;
use App\Filament\Pages\BreakdownReportPage;
use App\Filament\Pages\BriquettingOperationLogPage;
use App\Filament\Pages\OperationLogPage;
use App\Filament\Pages\OutputReportPage;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\BriquettingOperationLog;
use App\Models\BriquettingOperationLogMaster;
use App\Models\User;
use Filament\Panel;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class BriquettingOperationLogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $permissionMigration = require database_path('migrations/2026_09_01_045811_create_permission_tables.php');
        $permissionMigration->up();
        $migration = require database_path('migrations/2026_11_02_140757_create_briquetting_operation_logs_table.php');
        $migration->up();
        $operationLogsMigration = require database_path('migrations/2026_10_30_095223_create_operation_logs_table.php');
        $operationLogsMigration->up();
    }

    public function test_briquetting_operation_log_page_and_exports_require_authentication(): void
    {
        $this->get(route('filament.admin.pages.briquetting-operation-logs'))
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->get(route('briquetting-operation-logs.export-excel'))
            ->assertRedirect('/login');
    }

    public function test_briquetting_page_hides_results_and_exports_until_a_filter_is_applied(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog(
            '2026-10-22 13:55:45.151',
            'WARN',
            'Briquetting.Press',
            'Existing Briquetting operation log',
            '10229',
            '6804',
            'Truck full - press 2'
        );

        $this->get(route('filament.admin.pages.briquetting-operation-logs'))
            ->assertOk()
            ->assertSee('No Report Displayed Yet')
            ->assertSee('Loading operation logs')
            ->assertSee('Apply filters')
            ->assertDontSee('System operation records')
            ->assertDontSee('Existing Briquetting operation log')
            ->assertDontSee('Export Excel')
            ->assertDontSee('Export PDF');
    }

    public function test_briquetting_log_table_uses_the_same_columns_as_the_bds_log_table(): void
    {
        $operationLogColumns = Schema::getColumnListing('operation_logs');
        array_splice($operationLogColumns, 6, 0, ['master_id']);

        $this->assertSame(
            $operationLogColumns,
            Schema::getColumnListing('briquetting_operation_logs')
        );
    }

    public function test_authenticated_users_can_filter_and_view_briquetting_operation_logs(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog(
            '2026-10-22 13:55:45.151',
            'WARN',
            'Briquetting.Press',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10229>',
            '10229',
            '6804',
            'Truck full - press 2'
        );
        $this->insertLog(
            '2026-10-23 13:55:46.731',
            'INFO',
            'Briquetting.Controller',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10230>',
            '10230',
            '6805',
            'No truck detected - press 1'
        );

        $this->get(route('filament.admin.pages.briquetting-operation-logs', [
            'start_date' => '2026-10-22',
            'end_date' => '2026-10-22',
            'level' => 'WARN',
            'q' => '6804',
        ]))
            ->assertOk()
            ->assertSee('Briquetting Operation Log')
            ->assertSee('Truck full - press 2')
            ->assertSee('6804')
            ->assertSee('10229')
            ->assertDontSee('No truck detected - press 1')
            ->assertSee('13:55:45.151')
            ->assertSee('Export Excel');
    }

    public function test_briquetting_search_filter_without_dates_displays_matching_logs(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));
        $this->insertLog(
            '2026-10-22 13:55:45.151',
            'WARN',
            'Briquetting.Press',
            'Search-only Briquetting record',
            '10229',
            '6804',
            'Truck full - press 2'
        );

        $this->get(route('filament.admin.pages.briquetting-operation-logs', ['q' => 'Search-only']))
            ->assertOk()
            ->assertSee('Search-only Briquetting record')
            ->assertDontSee('No Report Displayed Yet')
            ->assertSee('Export Excel')
            ->assertSee('Export PDF');
    }

    public function test_technicians_can_only_open_breakdown_report(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Technician', 'role' => 'technician']));

        $this->assertFalse(BdsReportPage::canAccess());
        $this->assertFalse(OutputReportPage::canAccess());
        $this->assertFalse(UserResource::shouldRegisterNavigation());
        $this->assertFalse(RoleResource::shouldRegisterNavigation());

        $this->get(route('filament.admin.pages.breakdown-reports'))
            ->assertOk()
            ->assertSee('Breakdown Report')
            ->assertDontSee('BDS Operation Log')
            ->assertDontSee('Briquetting Operation Log')
            ->assertDontSee('Production Report')
            ->assertDontSee('Briquetting Report');

        $this->get(route('filament.admin.pages.dashboard'))
            ->assertForbidden();

        $this->get(route('filament.admin.pages.operation-logs'))
            ->assertForbidden();

        $this->get(route('filament.admin.pages.briquetting-operation-logs'))
            ->assertForbidden();

        $this->get(route('operation-logs.export-pdf', ['q' => 'test']))
            ->assertForbidden();

        $this->get(route('briquetting-operation-logs.export-excel', ['q' => 'test']))
            ->assertForbidden();

        $this->get(route('bds.certificate.print'))
            ->assertForbidden();

        $this->get(route('bds.output-report.print'))
            ->assertForbidden();
    }

    public function test_operators_can_access_all_reporting_and_operation_pages(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Operator', 'role' => 'operator']));

        $this->assertTrue(BdsReportPage::canAccess());
        $this->assertTrue(OutputReportPage::canAccess());
        $this->assertTrue(BreakdownReportPage::canAccess());
        $this->assertTrue(OperationLogPage::canAccess());
        $this->assertTrue(BriquettingOperationLogPage::canAccess());

        $this->get(route('filament.admin.pages.operation-logs'))
            ->assertOk()
            ->assertSee('Breakdown Report')
            ->assertSee('BDS Operation Log')
            ->assertSee('Briquetting Operation Log')
            ->assertSee('Production Report');
    }

    public function test_super_admin_can_access_all_reporting_and_operation_pages(): void
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'Test Super Admin', 'role' => 'super_admin']));

        $this->assertTrue(BdsReportPage::canAccess());
        $this->assertTrue(OutputReportPage::canAccess());
        $this->assertTrue(BreakdownReportPage::canAccess());
        $this->assertTrue(OperationLogPage::canAccess());
        $this->assertTrue(BriquettingOperationLogPage::canAccess());
        $this->assertTrue(UserResource::shouldRegisterNavigation());
        $this->assertTrue(RoleResource::shouldRegisterNavigation());
    }

    public function test_admin_role_can_access_panel_and_administration_navigation_without_spatie_role_assignment(): void
    {
        $admin = new User(['id' => 1, 'name' => 'Test Admin', 'role' => 'admin', 'is_admin' => true]);
        $this->actingAs($admin);

        $this->assertTrue($admin->isAdmin());
        $this->assertTrue($admin->canAccessPanel(app(Panel::class)));
        $this->assertTrue(UserResource::shouldRegisterNavigation());
        $this->assertTrue(RoleResource::shouldRegisterNavigation());
    }

    public function test_csv_command_imports_operation_log_columns_from_its_own_folder(): void
    {
        $directory = storage_path('framework/testing/briquetting-operation-logs-'.uniqid());
        File::ensureDirectoryExists($directory);

        try {
            file_put_contents(
                $directory.DIRECTORY_SEPARATOR.'briquetting.csv',
                implode("\n", [
                    'timestamp,thread_source,log_level,component_modul,message_detail',
                    '2026-10-22 13:55:45.151,PressController,WARN,Briquetting.Press,"Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10229>"',
                    '2026-10-22 13:55:46.151,PressController,WARN,Briquetting.Press,"Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <99999>"',
                ])
            );
            file_put_contents($directory.DIRECTORY_SEPARATOR.'ignored.log', 'Not a CSV file');
            $this->createMaster('10229', '6804', 'Fault', 'Truck full - press 2');

            $this->artisan('bds:import-briquetting-operation-logs', ['path' => $directory])
                ->assertExitCode(0);

            $this->assertDatabaseCount('briquetting_operation_logs', 1);
            $this->assertDatabaseHas('briquetting_operation_logs', [
                'timestamp' => '2026-10-22 13:55:45.151',
                'thread_source' => 'PressController',
                'log_level' => 'WARN',
                'component_modul' => 'Briquetting.Press',
                'message_detail' => 'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10229>',
            ]);
            $this->assertDatabaseCount('operation_logs', 0);
            $this->assertSame(1, BriquettingOperationLog::query()->whereHas('master')->count());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_log_command_imports_only_mapped_data_change_records_into_briquetting_logs(): void
    {
        $directory = storage_path('framework/testing/briquetting-text-logs-'.uniqid());
        File::ensureDirectoryExists($directory);

        try {
            $path = $directory.DIRECTORY_SEPARATOR.'briquetting.log';
            file_put_contents($path, implode("\n", [
                '2026-10-28 17:45:38,425 [ Thread #8] INFO  Mhs.Gateway.Destruction.Eag.Comm.OpcUACommunicationHandler @ HandleReceivedMessage : received new Message',
                '2026-10-28 17:45:43,420 [ Thread #3] INFO  OpcUaClient_opc.tcp://10.111.147.13:48040 @ OnSubscription_DataChanged :',
                'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10208>',
                '2026-10-28 17:45:43,429 [ Thread #3] INFO  Mhs.Gateway.Destruction.Eag.Comm.OpcUACommunicationHandler @ HandleReceivedMessage : received new Message',
                '2026-10-28 17:45:46,965 [ Thread #2] INFO  OpcUaClient_opc.tcp://10.111.147.13:48040 @ OnSubscription_DataChanged :',
                'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <99999>',
            ]));
            $master = $this->createMaster('10208', '6804', 'Fault', 'Briquet count press 1');

            $this->artisan('bds:import-briquetting-operation-logs', ['path' => $directory])
                ->expectsOutputToContain('1 log diimpor')
                ->assertExitCode(0);

            $this->assertDatabaseCount('briquetting_operation_logs', 1);
            $this->assertDatabaseHas('briquetting_operation_logs', [
                'timestamp' => '2026-10-28 17:45:43.420',
                'thread_source' => 'Thread #3',
                'log_level' => 'INFO',
                'component_modul' => 'OpcUaClient_opc.tcp://10.111.147.13:48040',
                'message_detail' => "OpcUaClient_opc.tcp://10.111.147.13:48040 @ OnSubscription_DataChanged :\nData Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10208>",
                'master_id' => $master->id,
            ]);
            $this->assertDatabaseCount('operation_logs', 0);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_csv_import_rolls_back_all_rows_when_a_log_level_is_invalid(): void
    {
        $directory = storage_path('framework/testing/briquetting-invalid-logs-'.uniqid());
        File::ensureDirectoryExists($directory);

        try {
            $path = $directory.DIRECTORY_SEPARATOR.'invalid.csv';
            file_put_contents($path, implode("\n", [
                'timestamp,thread_source,log_level,component_modul,message_detail',
                '2026-10-22 13:55:45.151,PressController,WARN,Briquetting.Press,Valid row',
                '2026-10-22 13:55:46.151,PressController,UNKNOWN,Briquetting.Press,Invalid row',
            ]));

            $this->artisan('bds:import-briquetting-operation-logs', ['path' => $path])
                ->expectsOutputToContain('Level log tidak dikenal pada baris 3: UNKNOWN')
                ->assertExitCode(1);

            $this->assertDatabaseCount('briquetting_operation_logs', 0);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_export_excel_download_contains_only_filtered_briquetting_logs(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));
        $this->insertLog(
            '2026-10-22 13:55:45.151',
            'ERROR',
            'Briquetting.Press',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10229> Matched exported log',
            '10229',
            '6804',
            'Truck full - press 2'
        );
        $this->insertLog(
            '2026-10-23 13:55:45.151',
            'INFO',
            'OtherModule',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10230> This log must be filtered out',
            '10230',
            '6805',
            'No truck detected - press 1'
        );

        $response = $this->get(route('briquetting-operation-logs.export-excel', [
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
            'attachment; filename=Briquetting-Operation-Log-',
            $response->headers->get('Content-Disposition')
        );

        $xlsxPath = $response->baseResponse->getFile()->getPathname();
        $archive = new ZipArchive;
        $opened = $archive->open($xlsxPath);

        try {
            $this->assertSame(true, $opened);

            $workbook = $archive->getFromName('xl/workbook.xml');
            $worksheet = $archive->getFromName('xl/worksheets/sheet1.xml');

            $this->assertIsString($workbook);
            $this->assertIsString($worksheet);
            $this->assertStringContainsString('name="Briquetting Operation Log"', $workbook);
            $this->assertStringContainsString('Period: 2026-10-22 to 2026-10-22', $worksheet);
            $this->assertStringContainsString('Mapped description', $worksheet);
            $this->assertStringContainsString('Recommended action', $worksheet);
            $this->assertStringContainsString('Code', $worksheet);
            $this->assertStringContainsString('10229', $worksheet);
            $this->assertStringContainsString('Matched exported log', $worksheet);
            $this->assertStringContainsString('Truck full - press 2', $worksheet);
            $this->assertStringContainsString('Check the Briquetting equipment', $worksheet);
            $this->assertStringNotContainsString('This log must be filtered out', $worksheet);
        } finally {
            if ($opened === true) {
                $archive->close();
            }
            if (is_file($xlsxPath)) {
                unlink($xlsxPath);
            }
        }
    }

    public function test_export_pdf_download_uses_briquetting_title_and_filtered_logs(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));
        $this->insertLog(
            '2026-10-22 13:55:45.151',
            'ERROR',
            'Briquetting.Press',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10229>',
            '10229',
            '6804',
            'Truck full - press 2'
        );
        $this->insertLog(
            '2026-10-23 13:55:45.151',
            'INFO',
            'OtherModule',
            'Data Changed: <DB26.DB_COM_MHS.Suction.SuctionBriquetCountPress1> = <10230>',
            '10230',
            '6805',
            'No truck detected - press 1'
        );

        $response = $this->get(route('briquetting-operation-logs.export-pdf', [
            'level' => 'ERROR',
            'q' => '10229',
        ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString(
            'attachment; filename="briquetting-operation-logs-',
            $response->headers->get('Content-Disposition')
        );
        $this->assertStringContainsString(strtoupper(bin2hex('BRIQUETTING OPERATION LOG')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Code')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Mapped description')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Recommended action')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('10229')), $response->getContent());
        $this->assertStringContainsString(strtoupper(bin2hex('Truck full - press 2')), $response->getContent());
        $this->assertStringContainsString(
            strtoupper(bin2hex('Check the Briquetting equipment')),
            $response->getContent()
        );
        $this->assertStringContainsString(strtoupper(bin2hex('Truck full - press 2')), $response->getContent());
        $this->assertStringNotContainsString(strtoupper(bin2hex('No truck detected - press 1')), $response->getContent());
    }

    public function test_export_endpoints_reject_unfiltered_briquetting_logs(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Test Operator']));

        $this->get(route('briquetting-operation-logs.export-pdf'))->assertStatus(422);
        $this->get(route('briquetting-operation-logs.export-excel'))->assertStatus(422);
    }

    private function insertLog(
        string $timestamp,
        string $level,
        string $component,
        string $detail,
        string $mappingValue,
        string $code,
        string $description
    ): void {
        $master = $this->createMaster($mappingValue, $code, 'Fault', $description);

        BriquettingOperationLog::query()->create([
            'timestamp' => $timestamp,
            'thread_source' => 'Briquetting queue',
            'log_level' => $level,
            'component_modul' => $component,
            'message_detail' => $detail,
            'master_id' => $master->id,
        ]);
    }

    private function createMaster(
        string $mappingValue,
        string $code,
        string $category,
        string $description
    ): BriquettingOperationLogMaster {
        return BriquettingOperationLogMaster::query()->create([
            'mapping_value' => $mappingValue,
            'code' => $code,
            'category' => $category,
            'description' => $description,
            'recommended_action' => 'Check the Briquetting equipment',
        ]);
    }
}
