<?php

use App\Livewire\Informes\Resolucion1604FamiliarCorrectionUploader;
use App\Livewire\Informes\Resolucion1604FamiliarUploader;
use App\Services\Resolucion1604\FamiliarColombia\Resolucion1604FamiliarCorrectionService;
use App\Services\Resolucion1604\FamiliarColombia\Resolucion1604FamiliarExcelReader;
use App\Services\Resolucion1604\FamiliarColombia\Resolucion1604FamiliarExporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    Storage::fake('local');
});

/** @return array<int, mixed> */
function familiar1604GuideRow(array $overrides = []): array
{
    return array_replace([
        '901533697', '44430', '44', '1', 'CC', '12345678', 'ANA PEREZ', '35', '0',
        'Z000', '2', 'FORM123', '1', 'AMLODIPINO 5 MG TABLETA', '55895-6',
        '2022M-06138-R3', 'FF025', 'LABORATORIO EJEMPLO', 'C08CA01', '5', '10',
        '01/07/2026 08:00', '05/07/2026 08:00', '96', '0', '', '4', '414', '4140',
        'FAC123', '06/07/2026', '0', 'RM123', 'JOSE PEREZ', '3', '2', 'CONTRATO-ORIGINAL', 'LOTE123', '5',
    ], $overrides);
}

/** @param array<string, array<int, array<int, mixed>>> $sheets */
function writeFamiliar1604GuideWorkbook(array $sheets): string
{
    $book = new Spreadsheet;
    foreach ($sheets as $name => $rows) {
        $sheet = $book->getSheetCount() === 1 && $book->getActiveSheet()->getHighestDataRow() === 1
            && $book->getActiveSheet()->getCell('A1')->getValue() === null
            ? $book->getActiveSheet() : $book->createSheet();
        $sheet->setTitle($name);
        $sheet->fromArray([Resolucion1604FamiliarExcelReader::FIELD_NAMES, ...$rows], null, 'A1', true);
    }
    $path = Storage::disk('local')->path('guide-'.Str::uuid().'.xlsx');
    try {
        (new Xlsx($book))->save($path);
    } finally {
        $book->disconnectWorksheets();
    }

    return $path;
}

test('normalizes the 39 fields according to the guide without replacing contracts or total costs', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        0 => '901.533.697-1', 1 => 'Maicao', 2 => 'La Guajira', 5 => '12.345-678',
        6 => 'Ana Pérez Muñoz', 8 => '', 13 => 'Amlodipino (5 mg)/tableta',
        17 => 'Laboratório, S.A.S.', 23 => '4', 27 => 414.6, 28 => 4146.2, 31 => '',
        32 => 'RM-123', 33 => 'José Pérez',
    ]), 6);

    expect($result['errors'])->toBeEmpty()
        ->and($result['values'])->toHaveCount(39)
        ->and($result['values'][0])->toBe('901533697')
        ->and($result['values'][1])->toBe('44430')
        ->and($result['values'][5])->toBe('12345678')
        ->and($result['values'][6])->toBe('ANA PEREZ MUÑOZ')
        ->and($result['values'][8])->toBe('0')
        ->and($result['values'][13])->toBe('AMLODIPINO 5 MG TABLETA')
        ->and($result['values'][17])->toBe('LABORATORIO S A S')
        ->and($result['values'][23])->toBe('96')
        ->and($result['values'][26])->toBe('4')
        ->and($result['values'][27])->toBe('415')
        ->and($result['values'][28])->toBe('4146')
        ->and($result['values'][31])->toBe('0')
        ->and($result['values'][32])->toBe('RM123')
        ->and($result['values'][33])->toBe('JOSE PEREZ')
        ->and($result['values'][36])->toBe('CONTRATO-ORIGINAL')
        ->and($result['warnings'])->not->toBeEmpty();
});

test('blocks missing mandatory information instead of inventing it', function (int $index) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([$index => '']), 8);
    expect(array_column($result['errors'], 'field_number'))->toContain($index + 1);
})->with([0, 3, 5, 6, 7, 9, 11, 12, 14, 15, 16, 17, 18, 19, 20, 21, 22, 24, 27, 28, 29, 30, 32, 33, 34, 35, 36, 37]);

test('only pending delivery date can remain blank and no pending uses cause five', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        25 => '05/07/2026 08:00', 38 => '1',
    ]), 2);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][25])->toBe('')
        ->and($result['values'][26])->toBe('4')
        ->and($result['values'][38])->toBe('5')
        ->and(array_keys($result['values'], '', true))->toBe([25]);
});

test('requires the pending cause and checks quantities and matching delivery dates', function (array $overrides, int $field) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow($overrides), 3);
    expect(array_column($result['errors'], 'field_number'))->toContain($field);
})->with([
    [[24 => '11', 38 => '1'], 25],
    [[24 => '1', 38 => '5'], 39],
    [[24 => '1', 38 => ''], 39],
    [[24 => '1', 25 => '04/07/2026 08:00', 38 => '1'], 26],
]);

test('completes the pending date from delivery without changing the supplied total', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        20 => '1', 24 => '1', 25 => '', 28 => '414', 38 => '1',
    ]), 2);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][25])->toBe('05/07/2026 08:00')
        ->and($result['values'][28])->toBe('414');
});

test('rejects invalid dates and chronological inversions', function (int $index, string $value) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([$index => $value]), 4);
    expect(array_column($result['errors'], 'field_number'))->toContain($index + 1);
})->with([[21, '31/02/2026 08:00'], [21, 'mañana'], [22, '30/06/2026 08:00'], [30, '31/02/2026'], [22, '05/07/2026 25:00']]);

test('converts Excel date serials and preserves fractional hours and days', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        21 => Date::PHPToExcel(new DateTimeImmutable('2026-07-01 08:00')),
        22 => Date::PHPToExcel(new DateTimeImmutable('2026-07-02 09:30')),
    ]), 2);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][21])->toBe('01/07/2026 08:00')
        ->and($result['values'][23])->toBe('25.5')
        ->and($result['values'][26])->toBe('1.0625');
});

test('checks the guide catalogs and department municipality relationship', function (array $overrides, int $field) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow($overrides), 2);
    expect(array_column($result['errors'], 'field_number'))->toContain($field);
})->with([[[1 => '99999'], 2], [[2 => '05'], 3], [[16 => 'FF999'], 17], [[1 => 'Maicao', 2 => '05'], 2]]);

test('restores DANE leading zeros from numeric Excel cells', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([1 => 5001, 2 => 5]), 2);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][1])->toBe('05001')
        ->and($result['values'][2])->toBe('05');
});

test('applies NA and device dose rules from the technology catalogs', function (string $code, string $expectedDose) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([16 => $code]), 2);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][18])->toBe('NA')
        ->and($result['values'][19])->toBe($expectedDose);
})->with([['170100', '0'], ['120101', '5']]);

test('rejects negative quantities and malformed identifiers and enums', function (int $index, string $value) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([$index => $value]), 2);
    expect(array_column($result['errors'], 'field_number'))->toContain($index + 1);
})->with([[5, 'ABC123'], [7, '-1'], [8, 'ABC'], [19, '-2'], [20, '-1'], [24, '-1'], [27, '-414'], [28, '$414'], [3, '9'], [34, '0'], [35, '4'], [4, 'C1'], [9, 'Z00*'], [11, '#FORM'], [14, '$55895'], [15, '**INVIMA'], [18, 'ATC!'], [29, 'FAC/1'], [36, 'CON$1'], [37, 'LOTE#1']]);

test('realigns shifted rows while requiring the missing contract modality', function () {
    $row = familiar1604GuideRow();
    array_splice($row, 3, 1);
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize($row, 2);
    expect($result['values'][3])->toBe('')
        ->and($result['values'][4])->toBe('CC')
        ->and($result['values'][36])->toBe('CONTRATO-ORIGINAL')
        ->and(array_column($result['errors'], 'field_number'))->toBe([4]);
});

test('selects the period sheet and reports invalid rows without silently dropping them', function () {
    $path = writeFamiliar1604GuideWorkbook([
        'JUNIO 2026' => [familiar1604GuideRow([11 => 'JUNIO'])],
        'JULIO 2026' => [familiar1604GuideRow(), familiar1604GuideRow([0 => ''])],
    ]);
    $result = app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07');
    expect($result['sheet_name'])->toBe('JULIO 2026')
        ->and($result['records'])->toHaveCount(2)
        ->and($result['errors'][0]['source_row'])->toBe(3)
        ->and($result['errors'][0]['field_name'])->toBe('NIT');
});

test('accepts a generic data sheet with annexes and ignores example rows', function () {
    $path = writeFamiliar1604GuideWorkbook([
        'Reporte' => [familiar1604GuideRow()],
        'EJEMPLO-INSTRUCTIVO' => [familiar1604GuideRow([11 => 'EJEMPLO'])],
        'DANE' => [],
    ]);
    $result = app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07');
    expect($result['sheet_name'])->toBe('Reporte')
        ->and($result['records'])->toHaveCount(1);
});

test('rejects ambiguous or wrong period sheets and example-only workbooks', function (array $names) {
    $sheets = [];
    foreach ($names as $name) {
        $sheets[$name] = [familiar1604GuideRow()];
    }
    $path = writeFamiliar1604GuideWorkbook($sheets);
    expect(fn () => app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07'))
        ->toThrow(RuntimeException::class);
})->with([[['JUNIO 2026']], [['Reporte', 'Otro reporte']], [['EJEMPLO-INSTRUCTIVO']]]);

test('rejects a shifted header even when the first and last fields match', function () {
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow()]]);
    $book = IOFactory::load($path);
    $book->getActiveSheet()->setCellValue('N1', 'CUM');
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();
    expect(fn () => app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07'))
        ->toThrow(RuntimeException::class);
});

test('exports ANSI with 39 fields and blocks incomplete reports', function () {
    $exporter = app(Resolucion1604FamiliarExporter::class);
    $invalidPath = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow([11 => ''])]]);
    $invalid = $exporter->export($invalidPath, '2026-07');
    expect($invalid['success'])->toBeFalse()
        ->and($invalid)->not->toHaveKey('txt_path');

    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow([6 => 'Ana Muñoz'])]]);
    $valid = $exporter->export($path, '2026-07');
    try {
        $raw = file_get_contents($valid['txt_path']);
        $fields = explode(';', mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'));
        expect($valid['success'])->toBeTrue()
            ->and($fields)->toHaveCount(39)
            ->and($fields[6])->toBe('ANA MUÑOZ')
            ->and($fields[23])->toBe('96')
            ->and($fields[25])->toBe('')
            ->and($fields[38])->toBe('5')
            ->and($raw)->not->toEndWith("\r\n");
    } finally {
        File::deleteDirectory(dirname($valid['txt_path']));
    }
});

test('the upload screen displays missing guide fields and blocks the download', function () {
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow([36 => ''])]]);
    $file = UploadedFile::fake()->createWithContent('reporte.xlsx', file_get_contents($path));
    Livewire::test(Resolucion1604FamiliarUploader::class)
        ->set('periodo', '2026-07')
        ->set('archivo', $file)
        ->call('generar')
        ->assertSet('generado', false)
        ->assertSet('resumen.invalidos', 1)
        ->assertSee('NUMERO_CONTRATO')
        ->assertSee('El campo es obligatorio según la guía.');
});

test('keeps records rejected for CUM and applies guide corrections to TXT files', function () {
    $original = familiar1604GuideRow([6 => 'Ana Pérez', 23 => '4']);
    Storage::disk('local')->put('original.txt', "\xEF\xBB\xBF".implode(';', $original));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El campo CUM no existe en la base de datos');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('corregido'),
    );
    $fields = explode(';', mb_convert_encoding(file_get_contents($result['txt_path']), 'UTF-8', 'Windows-1252'));
    expect($result['success'])->toBeFalse()
        ->and($result['original_records'])->toBe(1)
        ->and($result['final_records'])->toBe(1)
        ->and($result['excluded_records'])->toBe(0)
        ->and($result['manual_count'])->toBe(1)
        ->and($result['manual'][0]['cum'])->toBe('55895-6')
        ->and($fields[14])->toBe('55895-6')
        ->and($fields[6])->toBe('ANA PEREZ')
        ->and($fields[23])->toBe('96')
        ->and($result['txt_name'])->toBe('original.txt')
        ->and($result['audit'])->not->toBeEmpty();
});

test('checks guide fields in rejected TXT reports and preserves unmatched portal errors', function () {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow([36 => ''])));
    Storage::disk('local')->put('errors.txt', "Error línea 1 --> Verifique el contrato\r\nError linea 9 --> La línea no existe");
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('corregido'),
    );
    expect($result['manual_count'])->toBe(2)
        ->and($result['manual'][0]['message'])->toContain('NUMERO_CONTRATO')
        ->and($result['manual'][1]['reason'])->toBe('La línea indicada no existe en el TXT original.')
        ->and($result['final_records'])->toBe(1);
});

test('the guide screens describe the actual rules and preserve CUM records', function () {
    Livewire::test(Resolucion1604FamiliarUploader::class)
        ->assertSee('Entrega en horas y mora en días')
        ->assertSee('contrato y lote son obligatorios')
        ->assertDontSee('Cápita)')
        ->assertDontSee('circular anterior');

    Livewire::test(Resolucion1604FamiliarCorrectionUploader::class)
        ->assertSee('Se conserva el registro y se señala para revisión.')
        ->assertDontSee('Se excluye');
});

test('rejects invalid selected periods and never imports month-named examples', function (string $period, string $sheetName) {
    $path = writeFamiliar1604GuideWorkbook([$sheetName => [familiar1604GuideRow()]]);
    expect(fn () => app(Resolucion1604FamiliarExcelReader::class)->read($path, $period))
        ->toThrow(RuntimeException::class);
})->with([['2026-13', 'Reporte'], ['2026-7', 'Reporte'], ['2026-07', 'EJEMPLO JULIO 2026']]);

test('reads the exact 39 headers printed in the supplied guide', function () {
    $headers = [
        'NIT', 'MUNICIPIO', 'DEPARTAMENTO', 'MODALIDAD_DEL CONTRATO', 'TIPO_DOCUMENTO',
        'NUMERO_DOCUMENTO', 'NOMBRE_AFILIADO', 'EDAD_AFILIADO_ANO', 'TELÉFONOS Y/O CELULAR  (USUARIO)',
        'CODIGO_DX_PRINCIPAL', 'REGIMEN', 'NRO. FÓRMULA/AUTORIZACION/ID DE ENTREGA',
        'FINANCIAMIENTO_ DE_LA_TECNOLOGIA', 'NOMBRE_TECNOLOGIA_MEDICAMENTO_APME_DISPOSITIVOMEDICO_INSUMO',
        'CUM_EXPEDIENTE_SANITARIO', 'REGISTRO_SANITARIO_O_PERMISOSANITARIO', 'PRESENTACION_FARMACEUTICA',
        'LABORATORIO', 'ATC (APLICA SOLO EN MEDICAMENTOS)', 'DOSIS DIARIA DEFINIDA(DDD)', 'CANTIDAD_PRESCRITA',
        'FECHA_SOLICITUD', 'FECHA_ENTREGA', 'TIEMPO DE ENTREGA DEL MEDICAMENTO  (HORAS/DIAS)',
        'CANTIDAD_PENDIENTE', 'FECHA_ENTREGA_PENDIENTE', 'DIAS_MORA', 'COSTO UNITARIO', 'COSTO TOTAL',
        'NO_DE_FACTURA', 'FECHA FACTURA', 'CUOTA MODERADORA/COPAGO', 'REGISTRO MÉDICO',
        'NOMBRE Y APELLIDOS DEL  MÉDICO', 'OBSERVACIONES PARA PQRS- TUTELA ', 'TIPO DE DISPENSACION',
        'NUMERO DE CONTRATO', 'LOTE', 'OBSERVACIONES RELACIONADAS A LOS PENDIENTES',
    ];
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow()]]);
    $book = IOFactory::load($path);
    $book->getActiveSheet()->fromArray($headers, null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();
    $result = app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07');
    expect($result['errors'])->toBeEmpty()
        ->and($result['records'])->toHaveCount(1);
});

test('rejects multiple data sheets for the same month', function () {
    $path = writeFamiliar1604GuideWorkbook([
        'JULIO 2026' => [familiar1604GuideRow()], 'REPORTE JULIO 2026' => [familiar1604GuideRow()],
    ]);
    expect(fn () => app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07'))
        ->toThrow(RuntimeException::class, 'Hay varias hojas para el período seleccionado.');
});

test('downloads blocked Excel errors with original and normalized row context after upload cleanup', function () {
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [
        familiar1604GuideRow([6 => 'Ana Pérez', 11 => '']),
        familiar1604GuideRow([6 => 'PACIENTE VALIDO', 11 => 'FORMVALIDA']),
    ]]);
    $file = UploadedFile::fake()->createWithContent('mi-reporte.xlsx', file_get_contents($path));
    $component = Livewire::test(Resolucion1604FamiliarUploader::class)
        ->set('periodo', '2026-07')
        ->set('archivo', $file)
        ->call('generar')
        ->assertSet('generado', false)
        ->assertSet('resumen.invalidos', 1)
        ->assertSee('Descargar errores y validación')
        ->assertDontSee('Descargar TXT');

    expect(Storage::disk('local')->directories('uploads/resolucion1604-familiar'))->toBeEmpty();
    $name = $component->get('erroresName');
    $savedContent = file_get_contents($component->get('erroresPath'));
    $component->call('descargarErrores')->assertFileDownloaded($name, $savedContent, 'text/plain; charset=UTF-8');
    $content = base64_decode($component->effects['download']['content']);
    expect($content)->toStartWith("\xEF\xBB\xBF")
        ->toContain('Archivo: mi-reporte.xlsx', 'Periodo: 2026-07', 'Hoja: JULIO 2026', 'Registros: 2', 'Registros invalidos: 1')
        ->toContain('Fila 2 | Campo 12 NRO_FORMULA', 'El campo es obligatorio según la guía.', 'FILA EXCEL: 2')
        ->toContain('Original: Ana Pérez | Normalizado: ANA PEREZ', '39 OBSERVACION')
        ->not->toContain('PACIENTE VALIDO', 'FORMVALIDA');
});

test('downloads a valid TXT through Livewire and can also download applied corrections', function () {
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow([6 => 'Ana Pérez'])]]);
    $file = UploadedFile::fake()->createWithContent('validado.xlsx', file_get_contents($path));
    $component = Livewire::test(Resolucion1604FamiliarUploader::class)
        ->set('periodo', '2026-07')
        ->set('archivo', $file)
        ->call('generar')
        ->assertSet('generado', true)
        ->assertSee('Descargar TXT')
        ->assertSee('Descargar errores y validación');
    $txtPath = $component->get('txtPath');
    try {
        $component->call('descargarTxt')
            ->assertFileDownloaded('RESOLUCION_1604_FAMILIAR_COLOMBIA_072026.txt', file_get_contents($txtPath));
        $component->call('descargarErrores')->assertFileDownloaded();
        $content = base64_decode($component->effects['download']['content']);
        expect($content)->toContain('Estado: TXT generado', 'Errores: 0', 'ADVERTENCIAS Y CORRECCIONES APLICADAS', 'Ana Pérez');
    } finally {
        File::deleteDirectory(dirname($txtPath));
    }
});

test('provides a downloadable diagnostic when a workbook cannot be opened', function () {
    $file = UploadedFile::fake()->createWithContent('fallo.xlsx', 'Esto no es un Excel');
    $component = Livewire::test(Resolucion1604FamiliarUploader::class)
        ->set('periodo', '2026-07')
        ->set('archivo', $file)
        ->call('generar')
        ->assertSet('generado', false)
        ->assertSee('Descargar errores y validación')
        ->call('descargarErrores')
        ->assertFileDownloaded();
    $content = base64_decode($component->effects['download']['content']);
    expect($content)->toContain('Archivo: fallo.xlsx', 'No fue posible procesar el archivo:', 'El procesamiento se detuvo antes de obtener el detalle por fila.');
});

test('clears the previous diagnostic when starting a new validation or resetting', function () {
    $invalidPath = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow([11 => ''])]]);
    $validPath = writeFamiliar1604GuideWorkbook(['JULIO 2026' => [familiar1604GuideRow()]]);
    $component = Livewire::test(Resolucion1604FamiliarUploader::class)
        ->set('periodo', '2026-07')
        ->set('archivo', UploadedFile::fake()->createWithContent('invalido.xlsx', file_get_contents($invalidPath)))
        ->call('generar')
        ->assertSee('Descargar errores y validación')
        ->set('archivo', UploadedFile::fake()->createWithContent('valido.xlsx', file_get_contents($validPath)))
        ->call('generar')
        ->assertSet('generado', true)
        ->assertSet('erroresPath', null)
        ->assertSet('erroresName', null)
        ->assertDontSee('Descargar errores y validación');
    File::deleteDirectory(dirname($component->get('txtPath')));
    $component->call('reiniciar')
        ->assertSet('archivoNombre', null)
        ->assertSet('erroresPath', null)
        ->call('descargarErrores')
        ->assertNoFileDownloaded()
        ->assertSet('error', 'El reporte de errores ya no está disponible. Valida nuevamente el Excel.');
});

test('exposes the pending error download in the rejected TXT screen', function () {
    $component = Livewire::test(Resolucion1604FamiliarCorrectionUploader::class)
        ->set('archivoInforme', UploadedFile::fake()->createWithContent('original.txt', implode(';', familiar1604GuideRow())))
        ->set('archivoErrores', UploadedFile::fake()->createWithContent('errores.txt', 'Error linea 1 --> El campo CUM no existe en la base de datos'))
        ->call('corregir')
        ->assertSee('Descargar errores pendientes')
        ->call('descargarErroresSinRegla')
        ->assertFileDownloaded();
    $content = base64_decode($component->effects['download']['content']);
    expect($content)->toContain('REGISTRO ORIGINAL - 39 CAMPOS:', 'El campo CUM no existe en la base de datos', 'CUM = 55895-6');
});

test('converts unambiguous pharmacy descriptions using the supplied reference catalog', function (string $description, string $expectedCode) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([16 => $description]), 6);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][16])->toBe($expectedCode)
        ->and(array_column($result['warnings'], 'field_name'))->toContain('PRESENTACION_FARMACEUTICA');
})->with([
    ['TABLETA', 'FF071'], ['TABLETA CRECUBIERTA', 'FF071'], ['TABLETA RECUBIERTA', 'FF071'],
    ['GRAGEAS', 'FF071'], ['COMPRIMIDO RECUBIERTO', 'FF071'], ['JARABE', 'FF029'],
    ['TABLETA MASTICABLE', 'FF078'], ['CREMA TOPICO', 'FF007'], ['SOLCION INYECTABLE', 'FF051'],
    ['CÁPSULA DURA', 'FF005'], ['CAPSULA BLANDA', 'FF002'], ['CAPSULA DE LIBERACION RETARDADA', 'FF003'],
]);

test('keeps ambiguous or unknown presentations pending instead of guessing a drug form', function (string $description) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([16 => $description]), 6);
    expect(array_column($result['errors'], 'field_number'))->toContain(17)
        ->and($result['values'][16])->toBe($description);
})->with(['CAPSULA', 'INHALADOR', 'TABLETA NO IDENTIFICADA', 'FF999']);

test('removes year labels from ages and whitespace from registration codes', function (string $age, string $expectedAge) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        7 => $age, 15 => '2015 M-0004065-R1',
    ]), 9);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][7])->toBe($expectedAge)
        ->and($result['values'][15])->toBe('2015M-0004065-R1');
})->with([['7 AÑOS', '7'], ['40 AÑOS', '40'], ['1 año', '1'], ['0 anos', '0']]);

test('does not interpret unclear age labels as years', function (string $age) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([7 => $age]), 2);
    expect(array_column($result['errors'], 'field_number'))->toContain(8);
})->with(['-7 AÑOS', '7 MESES', '7 O 8 AÑOS']);

test('parses the timestamp formats found in the error report without treating two digit years as year 26', function (string $timestamp, string $expected) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        21 => '01/01/2026 00:00', 22 => $timestamp,
    ]), 6);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][22])->toBe($expected);
})->with([
    ['5/01/26/h2:22pm', '05/01/2026 14:22'],
    ['5/01/26/3:21PM', '05/01/2026 15:21'],
    ['9/01/26/H 2:39PM', '09/01/2026 14:39'],
    ['13/01/2026 H: 8:10AM', '13/01/2026 08:10'],
]);

test('recovers a misplaced delivery time only when the delivery dates agree', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        21 => 46031, 22 => 46031, 23 => '9/01/26/H 2:39PM',
    ]), 20);
    expect($result['errors'])->toBeEmpty()
        ->and($result['values'][22])->toBe('09/01/2026 14:39')
        ->and($result['values'][23])->toBe('14.65')
        ->and($result['values'][26])->toBe('0.610417');
});

test('does not replace a contradictory delivery year from a date misplaced in the time field', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        21 => 46027, 22 => 45662, 23 => '5/01/26/h2:22pm',
    ]), 6);
    expect($result['values'][22])->toBe('05/01/2025 00:00')
        ->and(array_column($result['errors'], 'field_number'))->toContain(23)
        ->and(implode(' ', array_column($result['warnings'], 'message')))->toContain('Conflicto de fechas', '2025', '2026');
});

test('preserves an explicit delivery time rather than overwriting it from the wrong column', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        21 => '09/01/2026 08:00', 22 => '09/01/2026 10:00', 23 => '9/01/26/H 2:39PM',
    ]), 20);
    expect($result['values'][22])->toBe('09/01/2026 10:00')
        ->and($result['values'][23])->toBe('2');
});

test('reports multiple diagnoses and missing business data without fabricating replacements', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([
        9 => 'E782/H539', 24 => '', 27 => '', 28 => '', 34 => '', 38 => 'N/A',
    ]), 20);
    expect(array_column($result['errors'], 'field_number'))->toContain(10, 25, 28, 29, 35)
        ->and(implode(' ', array_column($result['errors'], 'message')))->toContain('diagnóstico principal')
        ->and($result['values'][9])->toBe('E782/H539')
        ->and($result['values'][24])->toBe('')
        ->and($result['values'][27])->toBe('')
        ->and($result['values'][28])->toBe('')
        ->and($result['values'][34])->toBe('');
});

test('recalculates rejected totals and separates resolved errors from database rejections', function (string $quantity, string $pending, string $unit, string $wrongTotal, string $expected) {
    $original = implode(';', familiar1604GuideRow([20 => $quantity, 24 => $pending, 27 => $unit, 28 => $wrongTotal, 38 => $pending === '0' ? '5' : '1']));
    Storage::disk('local')->put('original.txt', $original);
    Storage::disk('local')->put('errors.txt', mb_convert_encoding(
        'Error línea 1 --> El valor del Campo COSTO_TOTAL, es diferente a la cantidad entregada multiplicada el costo unitario;El Número Contrato CONTRATO-ORIGINAL, no existe en la base de datos;',
        'Windows-1252', 'UTF-8',
    ));
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'enero.txt', Storage::disk('local')->path('salida'),
    );
    $fields = explode(';', mb_convert_encoding(file_get_contents($result['txt_path']), 'UTF-8', 'Windows-1252'));
    expect($fields[28])->toBe($expected)
        ->and($result['manual_count'])->toBe(1)
        ->and($result['manual'][0]['field_name'])->toBe('NUMERO_CONTRATO')
        ->and($result['requires_portal_validation'])->toBeTrue()
        ->and(Storage::disk('local')->get('original.txt'))->toBe($original);
})->with([['21', '0', '450', '9', '9450'], ['1', '0', '7500', '37500', '7500'], ['10', '2', '450', '9999', '3600']]);

test('resolves identifiable aerosol and numeric delivery errors without keeping stale portal messages', function () {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow([
        13 => 'SALBUTAMOL AEROSOL 100MCG', 16 => 'INHALADOR', 23 => '05/07/2026 08:00',
    ])));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El valor del Campo PRESENTACION_FARMACEUTICA, no cumple con el formato;El valor del Campo TIEMPO_ENTREGA, no cumple con el formato;');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'),
    );
    $fields = explode(';', file_get_contents($result['txt_path']));
    expect($result['success'])->toBeTrue()
        ->and($result['manual'])->toBeEmpty()
        ->and($fields[16])->toBe('FF001')
        ->and($fields[23])->toBe('96');
});

test('applies confirmed business data and dates while recalculating dependent values', function () {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow([
        9 => 'E782/H539', 14 => '19935124-', 18 => '', 22 => '05/07/2025 08:00',
        23 => '05/07/2025 08:00', 32 => '',
    ])));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El afiliado CC_12345678, no existe en la base de datos;El valor del Campo CUM, no existe en la base de datos;El valor del Campo CODIGO_DX, no existe en la base de datos;El valor del Campo REGISTRO_MEDICO, no puede estar vacio;El Número Contrato CONTRATO-ORIGINAL, no existe en la base de datos;La fecha de solcitud no puedes ser mayor a la fecha de entrega;El valor del Campo TIEMPO_ENTREGA, no cumple con el formato;');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'), [
            'contract' => 'CONTRATO-CONFIRMADO',
            'records' => [
                ['line' => 1, 'field' => 6, 'value' => '87654321'],
                ['line' => 1, 'field' => 10, 'value' => 'E782'],
                ['line' => 1, 'field' => 15, 'value' => '55895-6'],
                ['line' => 1, 'field' => 19, 'value' => 'C08CA01'],
                ['line' => 1, 'field' => 23, 'value' => '05/07/2026 08:00'],
                ['line' => 1, 'field' => 33, 'value' => 'RM456'],
            ],
        ],
    );
    $fields = explode(';', file_get_contents($result['txt_path']));
    expect($result['manual'])->toBeEmpty()
        ->and($fields[5])->toBe('87654321')
        ->and($fields[9])->toBe('E782')
        ->and($fields[22])->toBe('05/07/2026 08:00')
        ->and($fields[23])->toBe('96')
        ->and($fields[32])->toBe('RM456')
        ->and($fields[36])->toBe('CONTRATO-CONFIRMADO')
        ->and(array_column($result['audit'], 'action'))->toContain('DATO_CONFIRMADO');
});

test('does not mark an unchanged or still invalid code as a resolved database rejection', function (string $cum) {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow()));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El valor del Campo CUM, no existe en la base de datos;');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'), [
            'records' => [['line' => 1, 'field' => 15, 'value' => $cum]],
        ],
    );
    expect($result['success'])->toBeFalse()
        ->and($result['manual'][0]['field_name'])->toBe('CUM');
})->with(['55895-6', '19935124-']);

test('rejects invalid correction coordinates and delimiters before producing a file', function (array $change) {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow()));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> Verifique el contrato');
    expect(fn () => app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'), ['records' => [$change]],
    ))->toThrow(ValidationException::class);
    Storage::disk('local')->assertMissing('salida/original.txt');
})->with([
    [['line' => 2, 'field' => 15, 'value' => '55895-6']],
    [['line' => 1, 'field' => 40, 'value' => '55895-6']],
    [['line' => 1, 'field' => 15, 'value' => '55895;6']],
    [['line' => 1, 'field' => 15, 'value' => "55895\n6"]],
]);

test('detects incomplete medication CUMs without fabricating their suffixes', function (string $cum) {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([14 => $cum]), 14);
    expect($result['values'][14])->toBe($cum)
        ->and(array_column($result['errors'], 'field_number'))->toContain(15);
})->with(['19935124-', '1981505', '19942216']);

test('detects an invoice year after delivery without silently changing it', function () {
    $result = app(Resolucion1604FamiliarExcelReader::class)->normalize(familiar1604GuideRow([30 => '29/12/2027']), 11);
    expect($result['values'][30])->toBe('29/12/2027')
        ->and(array_column($result['errors'], 'field_number'))->toContain(31);
});

test('detects a shared CUM assigned to tablets and syrup in both workflows', function () {
    $rows = [familiar1604GuideRow([16 => 'FF071']), familiar1604GuideRow([13 => 'AMLODIPINO JARABE', 16 => 'FF029'])];
    $path = writeFamiliar1604GuideWorkbook(['JULIO 2026' => $rows]);
    $read = app(Resolucion1604FamiliarExcelReader::class)->read($path, '2026-07');
    expect(array_column($read['errors'], 'field_number'))->toBe([15, 15]);

    Storage::disk('local')->put('original.txt', implode("\r\n", array_map(fn (array $row): string => implode(';', $row), $rows)));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> Error nuevo del portal');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'),
    );
    expect($result['manual_count'])->toBe(3)
        ->and($result['manual'][0]['message'])->toContain('presentaciones farmacéuticas distintas')
        ->and($result['final_records'])->toBe(2);
});

test('allows confirmed corrections through Livewire and downloads the corrected file with its original name', function () {
    $component = Livewire::test(Resolucion1604FamiliarCorrectionUploader::class)
        ->set('archivoInforme', UploadedFile::fake()->createWithContent('enero.txt', implode(';', familiar1604GuideRow([32 => '']))))
        ->set('archivoErrores', UploadedFile::fake()->createWithContent('errores.txt', 'Error linea 1 --> El valor del Campo REGISTRO_MEDICO, no puede estar vacio;El Número Contrato CONTRATO-ORIGINAL, no existe en la base de datos;'))
        ->call('corregir')
        ->assertSet('resumen.manuales', 2)
        ->assertSee('Corregir este dato')
        ->call('agregarAjuste', 1, 33)
        ->set('ajustesConfirmados.0.value', 'RM456')
        ->set('contratoConfirmado', 'CONTRATO-CONFIRMADO')
        ->call('corregir')
        ->assertSet('resumen.manuales', 0)
        ->assertSee('valida nuevamente el TXT en Familiar.')
        ->call('descargarTxt')
        ->assertFileDownloaded('enero.txt');
    $content = base64_decode($component->effects['download']['content']);
    expect(explode(';', $content)[32])->toBe('RM456')
        ->and(explode(';', $content)[36])->toBe('CONTRATO-CONFIRMADO');
    $component->call('reiniciar')->assertSet('ajustesConfirmados', [])->assertSet('contratoConfirmado', '');
});

test('preserves unknown portal rules and does not recalculate costs without the recognized arithmetic rejection', function () {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow([28 => '9', 23 => '4'])));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El valor del Campo COSTO_TOTAL requiere autorización especial;El valor del Campo TIEMPO_ENTREGA está fuera del período contratado;');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'),
    );
    expect($result['manual_count'])->toBe(2)
        ->and(explode(';', file_get_contents($result['txt_path']))[28])->toBe('9')
        ->and($result['manual'][1]['message'])->toContain('período contratado');
});

test('does not recalculate a total using an invalid pending quantity', function () {
    Storage::disk('local')->put('original.txt', implode(';', familiar1604GuideRow([20 => '1', 24 => '2', 28 => '9', 38 => '1'])));
    Storage::disk('local')->put('errors.txt', 'Error linea 1 --> El valor del Campo COSTO_TOTAL, es diferente a la cantidad entregada multiplicada el costo unitario;');
    $result = app(Resolucion1604FamiliarCorrectionService::class)->correct(
        Storage::disk('local')->path('original.txt'), Storage::disk('local')->path('errors.txt'),
        'original.txt', Storage::disk('local')->path('salida'),
    );
    expect($result['success'])->toBeFalse()
        ->and(explode(';', file_get_contents($result['txt_path']))[28])->toBe('9')
        ->and(array_column($result['manual'], 'field_name'))->toContain('CANTIDAD_PENDIENTE', 'COSTO_TOTAL');
});

test('removing an edit keeps the remaining input keys stable', function () {
    Livewire::test(Resolucion1604FamiliarCorrectionUploader::class)
        ->call('agregarAjuste', 1, 15)
        ->call('agregarAjuste', 2, 33)
        ->set('ajustesConfirmados.1.value', 'RM456')
        ->call('quitarAjuste', 0)
        ->assertSet('ajustesConfirmados.1.value', 'RM456');
});
