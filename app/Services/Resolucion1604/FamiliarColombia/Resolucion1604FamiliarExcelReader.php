<?php

namespace App\Services\Resolucion1604\FamiliarColombia;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

final class Resolucion1604FamiliarExcelReader
{
    public const FIELD_COUNT = 39;

    /** @var array<string, list<string>>|null */
    private ?array $municipalityCodesByName = null;

    /** @var array<int, string> */
    public const FIELD_NAMES = [
        'NIT',
        'MUNICIPIO',
        'DEPARTAMENTO',
        'MODALIDAD_CONTRATO',
        'TIPO_DOCUMENTO',
        'NUMERO_DOCUMENTO',
        'NOMBRE_AFILIADO',
        'EDAD_AFILIADO',
        'TELEFONO_AFILIADO',
        'CODIGO_DX',
        'REGIMEN',
        'NRO_FORMULA',
        'FINANCIAMIENTO',
        'NOMBRE_TECNOLOGIA',
        'CUM',
        'REGISTRO_SANITARIO',
        'PRESENTACION_FARMACEUTICA',
        'LABORATORIO',
        'ATC',
        'DOSIS_DIARIA',
        'CANTIDAD_PRESCRITA',
        'FECHA_SOLICITUD',
        'FECHA_ENTREGA',
        'TIEMPO_ENTREGA',
        'CANTIDAD_PENDIENTE',
        'FECHA_ENTREGA_PENDIENTE',
        'DIAS_MORA',
        'COSTO_UNITARIO',
        'COSTO_TOTAL',
        'NO_DE_FACTURA',
        'FECHA_FACTURA',
        'CUOTA_MODERADORA',
        'REGISTRO_MEDICO',
        'NOMBRE_MEDICO',
        'OBSERVACION_PQRS_TUTELA',
        'TIPO_DISPENSACION',
        'NUMERO_CONTRATO',
        'LOTE',
        'OBSERVACION',
    ];

    /** @return array{sheet_name: string, header_row: int, records: array, errors: array, warnings: array} */
    public function read(string $path, string $period): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('No se encontró el Excel que será procesado.');
        }
        $periodDate = $this->parseDate($period, ['Y-m']);
        if ($periodDate === null || ! preg_match('/^\d{4}-\d{2}$/D', $period)) {
            throw new RuntimeException('El período seleccionado no es válido.');
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }
        if (method_exists($reader, 'setIgnoreRowsWithNoCells')) {
            $reader->setIgnoreRowsWithNoCells(true);
        }
        $sheetNames = $reader->listWorksheetNames($path);
        $targetSheetName = $this->findPeriodSheetName($sheetNames, $periodDate);
        $candidates = $targetSheetName !== null ? [$targetSheetName] : array_values(array_filter(
            $sheetNames,
            fn (string $name): bool => $this->isGenericDataSheet($name),
        ));
        $spreadsheet = null;
        $worksheet = null;
        $headerRow = null;

        foreach ($candidates as $candidate) {
            $reader->setLoadSheetsOnly([$candidate]);
            $candidateBook = $reader->load($path);
            $candidateSheet = $candidateBook->getSheetByName($candidate);
            $candidateHeader = $candidateSheet !== null ? $this->findHeaderRow($candidateSheet) : null;
            if ($candidateHeader === null) {
                $candidateBook->disconnectWorksheets();

                continue;
            }
            if ($worksheet !== null) {
                $candidateBook->disconnectWorksheets();
                $spreadsheet?->disconnectWorksheets();
                throw new RuntimeException('Hay varias hojas de datos sin período. Nombra la hoja con el mes y año que deseas procesar.');
            }
            $spreadsheet = $candidateBook;
            $worksheet = $candidateSheet;
            $headerRow = $candidateHeader;
        }
        if ($worksheet === null || $headerRow === null) {
            throw new RuntimeException('No se encontró una hoja de datos de '.$this->monthName((int) $periodDate->format('n')).' '.$periodDate->format('Y').' con los 39 encabezados. Las hojas de ejemplo e instructivos no se procesan.');
        }

        try {
            $records = [];
            $errors = [];
            $warnings = [];
            $highestRow = $worksheet->getHighestDataRow();
            for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
                $values = [];
                for ($column = 1; $column <= self::FIELD_COUNT; $column++) {
                    $values[] = $this->readCell($worksheet, $column, $row);
                }
                if ($this->isEmptyRow($values) || $this->findHeaderRowAt($worksheet, $row)) {
                    continue;
                }
                $result = $this->normalize($values, $row);
                $records[] = [
                    'source_row' => $row,
                    'values' => $result['values'],
                    ...($result['errors'] !== [] ? ['original_values' => array_map(fn (mixed $value): string => $this->cleanText($value), $values)] : []),
                ];
                array_push($errors, ...$result['errors']);
                array_push($warnings, ...$result['warnings']);
            }
            if ($records === []) {
                throw new RuntimeException('La hoja del período no contiene registros para procesar.');
            }

            array_push($errors, ...$this->validatePresentationsAcrossRecords($records));

            return ['sheet_name' => $worksheet->getTitle(), 'header_row' => $headerRow,
                'records' => $records, 'errors' => $errors, 'warnings' => $warnings];
        } finally {
            $spreadsheet?->disconnectWorksheets();
        }
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array{values: array<int, string>, errors: array, warnings: array}
     */
    public function normalize(array $values, int $row): array
    {
        $warnings = [];
        $errors = [];
        $documentType = strtoupper($this->cleanText($values[3] ?? null));
        if (in_array($documentType, ['CC', 'TI', 'RC', 'CE', 'PA', 'PE', 'PT', 'MS', 'AS', 'CD', 'NV', 'SC', 'CN'], true)) {
            $values = array_merge(array_slice($values, 0, 3), [''], array_slice($values, 3, 35));
            $warnings[] = $this->warning($row, 3, '', 'Se normalizó la alineación de la fila. Debes completar la modalidad del contrato.');
        }
        $values = array_pad(array_slice($values, 0, self::FIELD_COUNT), self::FIELD_COUNT, '');
        $record = array_map(fn (mixed $value): string => $this->cleanText($value), $values);
        $record[0] = $this->normalizeNit($values[0]);
        $record[2] = $this->normalizeDepartment($values[2]);
        $record[1] = $this->normalizeMunicipality($values[1], $record[2]);
        $record[4] = strtoupper($record[4]);
        $record[5] = $this->numericIdentifier($values[5]);
        foreach ([6, 33] as $index) {
            $record[$index] = $this->unaccentedUpper($record[$index]);
        }
        $record[8] = $record[8] === '' ? '0' : $this->numericIdentifier($values[8]);
        $record[9] = strtoupper($record[9]);
        $record[10] = match ($this->normalizeHeader($record[10])) {
            'contributivo', 'contributiva' => '1',
            'subsidiado', 'subsidiada', 'sudsidiado' => '2',
            default => $record[10],
        };
        foreach ([13, 17] as $index) {
            $record[$index] = trim(preg_replace('/[^A-ZÑ0-9\s]/u', ' ', $this->unaccentedUpper($record[$index])) ?? '');
            $record[$index] = Str::squish($record[$index]);
        }
        $record[16] = $this->normalizePresentation($record[16]);
        if ($record[16] === 'INHALADOR' && preg_match('/\bAEROSOL\b/', $record[13])) {
            $record[16] = 'FF001';
        }
        $record[15] = preg_replace('/\s+/u', '', $record[15]) ?? $record[15];
        $record[18] = strtoupper($record[18]);
        $record[32] = preg_replace('/[\s.,*\/$\-_()]+/u', '', $record[32]) ?? $record[32];
        foreach ([3, 7, 12, 19, 20, 23, 24, 26, 27, 28, 31, 34, 35] as $index) {
            $record[$index] = $this->numericText($values[$index]);
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:AÑOS?|ANOS?)$/iu', $this->cleanText($values[7]), $age)) {
            $record[7] = $this->numericText($age[1]);
        }
        $technologyType = config('resolucion1604_familiar_catalogs.presentations.'.$record[16]);
        if (in_array($technologyType, ['dispositivo', 'apme'], true)) {
            $record[18] = 'NA';
        }
        if ($technologyType === 'dispositivo') {
            $record[19] = '0';
        }
        if ($record[31] === '') {
            $record[31] = '0';
        }
        foreach ([27, 28, 31] as $index) {
            if ($this->isNonnegativeNumber($record[$index])) {
                $record[$index] = number_format(round((float) $record[$index]), 0, '.', '');
            }
        }
        foreach ([21, 22, 25] as $index) {
            $record[$index] = $this->dateText($values[$index], true);
        }
        $record[30] = $this->dateText($values[30], false);
        $request = $this->parseDate($record[21], ['d/m/Y H:i']);
        $delivery = $this->parseDate($record[22], ['d/m/Y H:i']);
        if (! is_numeric($values[23])) {
            $misplacedDelivery = $this->parseDate($this->dateText($values[23], true), ['d/m/Y H:i']);
            if ($delivery !== null && $misplacedDelivery !== null) {
                if ($delivery->format('Y-m-d') === $misplacedDelivery->format('Y-m-d')
                    && $this->isDateWithoutTime($values[22])) {
                    $record[22] = $misplacedDelivery->format('d/m/Y H:i');
                    $delivery = $misplacedDelivery;
                    $warnings[] = $this->warning($row, 22, $this->cleanText($values[22]),
                        'Se normalizó la hora de entrega desde la fecha completa recibida en TIEMPO_ENTREGA; ambas fechas coinciden.');
                } elseif ($delivery->format('Y-m-d') !== $misplacedDelivery->format('Y-m-d')) {
                    $warnings[] = $this->warning($row, 22, $this->cleanText($values[22]),
                        'Conflicto de fechas: FECHA_ENTREGA indica '.$delivery->format('d/m/Y').' y TIEMPO_ENTREGA contiene '.$misplacedDelivery->format('d/m/Y H:i').'. Debes confirmar la fecha real.');
                }
            }
        }
        if ($request !== null && $delivery !== null && $delivery >= $request) {
            $seconds = $delivery->getTimestamp() - $request->getTimestamp();
            $record[23] = $this->formatNumber($seconds / 3600);
            $record[26] = $this->formatNumber($seconds / 86400);
        }
        if ($record[24] === '0') {
            $record[25] = '';
            $record[38] = '5';
        } elseif ($this->isNonnegativeNumber($record[24]) && (float) $record[24] > 0) {
            if ($record[25] === '' && $delivery !== null) {
                $record[25] = $record[22];
            }
        }
        foreach ($record as $index => $value) {
            $original = $this->cleanText($values[$index]);
            if ($value !== $original) {
                $warnings[] = $this->warning($row, $index, $original, 'Se normalizó automáticamente según la guía: '.($value === '' ? '(vacío)' : $value).'.');
            }
        }
        $this->validateRecord($record, $row, $errors);

        return ['values' => $record, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @param  array<int, string>  $record
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function validateRecord(array $record, int $row, array &$errors): void
    {
        foreach ($record as $index => $value) {
            if ($index !== 25 && $value === '') {
                $errors[] = $this->error($row, $index, $value, 'El campo es obligatorio según la guía.');
            }
        }
        foreach ([0, 5, 8, 27, 28, 31] as $index) {
            if ($record[$index] !== '' && ! ctype_digit($record[$index])) {
                $errors[] = $this->error($row, $index, $record[$index], 'Debe contener únicamente números enteros sin separadores.');
            }
        }
        foreach ([7, 19, 20, 23, 24, 26] as $index) {
            if ($record[$index] !== '' && ! $this->isNonnegativeNumber($record[$index])) {
                $errors[] = $this->error($row, $index, $record[$index], 'Debe contener un número mayor o igual a cero.');
            }
        }
        $municipalities = config('resolucion1604_familiar_catalogs.municipalities', []);
        $departments = config('resolucion1604_familiar_catalogs.departments', []);
        if (! preg_match('/^\d{5}$/', $record[1]) || ! isset($municipalities[$record[1]])) {
            $errors[] = $this->error($row, 1, $record[1], 'Debe ser un código DANE de municipio de 5 dígitos incluido en la guía.');
        }
        if (! preg_match('/^\d{2}$/', $record[2]) || ! isset($departments[$record[2]])) {
            $errors[] = $this->error($row, 2, $record[2], 'Debe ser un código DANE de departamento de 2 dígitos incluido en la guía.');
        } elseif (substr($record[1], 0, 2) !== $record[2]) {
            $errors[] = $this->error($row, 2, $record[2], 'El departamento debe coincidir con los primeros 2 dígitos del municipio.');
        }
        foreach ([3 => ['1', '2', '3', '4', '5'], 10 => ['1', '2'], 12 => ['1', '2'], 34 => ['1', '2', '3'], 35 => ['1', '2', '3']] as $index => $allowed) {
            if ($record[$index] !== '' && ! in_array($record[$index], $allowed, true)) {
                $errors[] = $this->error($row, $index, $record[$index], 'Valores permitidos según la guía: '.implode(', ', $allowed).'.');
            }
        }
        if ($record[4] !== '' && ! preg_match('/^[A-Z]{2}$/', $record[4])) {
            $errors[] = $this->error($row, 4, $record[4], 'El tipo de documento debe tener 2 letras sin agregados.');
        }
        if ($record[32] !== '' && ! preg_match('/^[A-Za-z0-9]+$/', $record[32])) {
            $errors[] = $this->error($row, 32, $record[32], 'El registro médico debe ser alfanumérico sin agregados.');
        }
        foreach ([9, 11, 14, 15, 18, 29, 36, 37] as $index) {
            if ($record[$index] !== '' && ! preg_match('/^[A-Za-z0-9-]+$/D', $record[$index])) {
                $message = $index === 9 && preg_match('/[\/|,;]/', $record[$index])
                    ? 'Se recibieron varios diagnósticos. Debes indicar únicamente el diagnóstico principal; no se selecciona uno automáticamente.'
                    : 'Debe contener un código alfanumérico sin agregados; se admite el guion del código o contrato.';
                $errors[] = $this->error($row, $index, $record[$index], $message);
            }
        }
        $technologyType = config('resolucion1604_familiar_catalogs.presentations.'.$record[16]);
        if ($technologyType === null) {
            $errors[] = $this->error($row, 16, $record[16], 'Debes indicar el código del anexo o su descripción exacta. Cápsula e inhalador sin especificar el tipo no identifican una presentación única.');
        }
        if ($technologyType === 'medicamento' && $record[14] !== '' && ! preg_match('/^\d+-\d+$/D', $record[14])) {
            $errors[] = $this->error($row, 14, $record[14], 'Verifica el CUM completo del medicamento, incluido el consecutivo después del guion. No se puede deducir del nombre.');
        }
        if (in_array($technologyType, ['dispositivo', 'apme'], true) && $record[18] !== 'NA') {
            $errors[] = $this->error($row, 18, $record[18], 'Para tecnologías distintas de medicamentos el ATC debe ser NA.');
        }
        if ($technologyType === 'dispositivo' && $record[19] !== '0') {
            $errors[] = $this->error($row, 19, $record[19], 'Para dispositivos médicos la dosis diaria debe ser 0.');
        }
        $request = $this->parseDate($record[21], ['d/m/Y H:i']);
        $delivery = $this->parseDate($record[22], ['d/m/Y H:i']);
        foreach ([21, 22, 30] as $index) {
            $format = $index === 30 ? 'd/m/Y' : 'd/m/Y H:i';
            if ($record[$index] !== '' && $this->parseDate($record[$index], [$format]) === null) {
                $errors[] = $this->error($row, $index, $record[$index], 'Fecha inválida. Formato requerido: '.($index === 30 ? 'DD/MM/AAAA' : 'DD/MM/AAAA HH:MM').'.');
            }
        }
        if ($request !== null && $delivery !== null && $delivery < $request) {
            $errors[] = $this->error($row, 22, $record[22], 'La entrega no puede ser anterior a la solicitud.');
        }
        $invoice = $this->parseDate($record[30], ['d/m/Y']);
        if ($invoice !== null && $delivery !== null && $invoice->format('Y') > $delivery->format('Y')) {
            $errors[] = $this->error($row, 30, $record[30], 'La factura corresponde a un año posterior a la entrega. Confirma la fecha real de la factura.');
        }
        if ($this->isNonnegativeNumber($record[24]) && $this->isNonnegativeNumber($record[20]) && (float) $record[24] > (float) $record[20]) {
            $errors[] = $this->error($row, 24, $record[24], 'La cantidad pendiente no puede superar la cantidad prescrita.');
        }
        if ($this->isNonnegativeNumber($record[24]) && (float) $record[24] > 0) {
            if ($this->parseDate($record[25], ['d/m/Y H:i']) === null || $record[25] !== $record[22]) {
                $errors[] = $this->error($row, 25, $record[25], 'Con pendientes, la fecha es obligatoria y debe coincidir con la fecha de entrega.');
            }
            if (! in_array($record[38], ['1', '2', '3', '4'], true)) {
                $errors[] = $this->error($row, 38, $record[38], 'Con pendientes debes indicar la causa: 1 desabastecimiento, 2 calidad, 3 logística o 4 financiera.');
            }
        }
    }

    /**
     * @param  array<int, array{source_row: int, values: array<int, string>}>  $records
     * @return array<int, array<string, mixed>>
     */
    public function validatePresentationsAcrossRecords(array $records): array
    {
        $presentations = [];
        foreach ($records as $record) {
            $values = $record['values'];
            if ($values[14] !== '' && config('resolucion1604_familiar_catalogs.presentations.'.$values[16]) === 'medicamento') {
                $presentations[$values[14]][$values[16]] = true;
            }
        }
        $errors = [];
        foreach ($records as $record) {
            $values = $record['values'];
            if (count($presentations[$values[14]] ?? []) > 1) {
                $errors[] = $this->error($record['source_row'], 14, $values[14],
                    'El mismo CUM se utiliza con presentaciones farmacéuticas distintas en este archivo. Confirma el CUM y la presentación del producto dispensado.');
            }
        }

        return $errors;
    }

    /** @param array<int, string> $sheetNames */
    private function findPeriodSheetName(array $sheetNames, DateTimeImmutable $period): ?string
    {
        $month = $this->normalizeHeader($this->monthName((int) $period->format('n')));
        $matches = [];
        foreach ($sheetNames as $name) {
            $normalized = $this->normalizeHeader($name);
            if (preg_match('/ejemplo|instructivo/', $normalized)) {
                continue;
            }
            if (preg_match('/\b'.$month.'\b/', $normalized)
                && (! preg_match('/\b\d{4}\b/', $normalized) || preg_match('/\b'.$period->format('Y').'\b/', $normalized))) {
                $matches[] = $name;
            }
        }
        if (count($matches) > 1) {
            throw new RuntimeException('Hay varias hojas para el período seleccionado. Deja una única hoja de datos para ese mes y año.');
        }

        return $matches[0] ?? null;
    }

    private function isGenericDataSheet(string $name): bool
    {
        $normalized = $this->normalizeHeader($name);
        if (preg_match('/ejemplo|instructivo|\b20\d{2}\b/', $normalized)) {
            return false;
        }
        foreach (range(1, 12) as $month) {
            if (preg_match('/\b'.$this->normalizeHeader($this->monthName($month)).'\b/', $normalized)) {
                return false;
            }
        }

        return ! in_array($normalized, ['dane', 'forma farmaceutica', 'dispositivos medicos e insumos', 'apme'], true);
    }

    private function findHeaderRow(Worksheet $worksheet): ?int
    {
        for ($row = 1; $row <= min(30, $worksheet->getHighestDataRow()); $row++) {
            if ($this->findHeaderRowAt($worksheet, $row)) {
                return $row;
            }
        }

        return null;
    }

    private function findHeaderRowAt(Worksheet $worksheet, int $row): bool
    {
        if ($this->normalizeHeader((string) $worksheet->getCell([1, $row])->getValue()) !== 'nit') {
            return false;
        }
        $aliases = [
            3 => ['modalidad del contrato'], 7 => ['edad afiliado ano'],
            8 => ['telefonos y o celular usuario', 'telefonos y o celular'],
            9 => ['codigo dx principal'],
            11 => ['nro formula autorizacion id de entrega', 'nro formula'],
            12 => ['financiamiento de la tecnologia'],
            13 => ['nombre tecnologia medicamento apme dispositivomedico insumo'],
            14 => ['cum expediente sanitario'], 15 => ['registro sanitario o permisosanitario'],
            18 => ['atc aplica solo en medicamentos'], 19 => ['dosis diaria definida ddd'],
            23 => ['tiempo de entrega del medicamento horas dias', 'tiempo de entrega del medicamento'],
            29 => ['no de factura'], 31 => ['cuota moderadora copago'],
            33 => ['nombre y apellidos del medico'], 34 => ['observaciones para pqrs tutela'],
            35 => ['tipo de dispensacion'], 36 => ['numero de contrato', 'contrato'],
            38 => ['observaciones relacionadas a los pendientes'],
        ];
        foreach (self::FIELD_NAMES as $index => $fieldName) {
            $header = $this->normalizeHeader((string) $worksheet->getCell([$index + 1, $row])->getValue());
            if (! in_array($header, [$this->normalizeHeader($fieldName), ...($aliases[$index] ?? [])], true)) {
                return false;
            }
        }

        return true;
    }

    private function readCell(Worksheet $worksheet, int $column, int $row): mixed
    {
        $cell = $worksheet->getCell([$column, $row]);
        try {
            return $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
        } catch (Throwable) {
            return $cell->getValue();
        }
    }

    /** @param array<int, mixed> $values */
    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeDepartment(mixed $value): string
    {
        $text = $this->cleanText($value);
        if (ctype_digit($text) && strlen($text) <= 2) {
            return str_pad($text, 2, '0', STR_PAD_LEFT);
        }
        $normalized = $this->normalizeHeader($text);
        if ($normalized === 'guajira') {
            $normalized = 'la guajira';
        }
        foreach (config('resolucion1604_familiar_catalogs.departments', []) as $code => $name) {
            if ($normalized === $this->normalizeHeader($name)) {
                return str_pad((string) $code, 2, '0', STR_PAD_LEFT);
            }
        }

        return $text;
    }

    private function normalizeMunicipality(mixed $value, string $department): string
    {
        $text = $this->cleanText($value);
        if (ctype_digit($text) && strlen($text) <= 5) {
            return str_pad($text, 5, '0', STR_PAD_LEFT);
        }
        if ($this->municipalityCodesByName === null) {
            $this->municipalityCodesByName = [];
            foreach (config('resolucion1604_familiar_catalogs.municipalities', []) as $code => $name) {
                $this->municipalityCodesByName[$this->normalizeHeader($name)][] = str_pad((string) $code, 5, '0', STR_PAD_LEFT);
            }
        }
        $matches = array_values(array_filter(
            $this->municipalityCodesByName[$this->normalizeHeader($text)] ?? [],
            static fn (string $code): bool => $department === '' || substr($code, 0, 2) === $department,
        ));

        return count($matches) === 1 ? $matches[0] : $text;
    }

    private function normalizePresentation(string $value): string
    {
        $code = strtoupper($value);
        if (config('resolucion1604_familiar_catalogs.presentations.'.$code) !== null) {
            return $code;
        }
        $name = $this->normalizeHeader($value);
        $alias = config('resolucion1604_familiar_catalogs.presentation_aliases.'.$name);
        if (is_string($alias)) {
            return $alias;
        }
        $matches = [];
        foreach (config('resolucion1604_familiar_catalogs.presentation_names', []) as $candidate => $description) {
            $label = trim(explode('(', $description, 2)[0]);
            if ($name === $this->normalizeHeader($label)) {
                $matches[] = $candidate;
            }
        }

        return count($matches) === 1 ? $matches[0] : $code;
    }

    private function isDateWithoutTime(mixed $value): bool
    {
        if (is_numeric($value)) {
            return (float) $value > 1000 && floor((float) $value) === (float) $value;
        }

        return $this->parseDate($this->cleanText($value), ['d/m/Y', 'd-m-Y', 'Y-m-d']) !== null;
    }

    private function normalizeNit(mixed $value): string
    {
        $text = preg_replace('/[.\s]+/', '', $this->cleanText($value)) ?? '';
        if (preg_match('/^(\d+)-\d$/', $text, $match)) {
            return $match[1];
        }

        return $text;
    }

    private function numericIdentifier(mixed $value): string
    {
        return preg_replace('/[\s.,*\/$\-_()]+/u', '', $this->cleanText($value)) ?? '';
    }

    private function unaccentedUpper(string $value): string
    {
        return strtr(mb_strtoupper($value, 'UTF-8'), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);
    }

    private function cleanText(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d/m/Y H:i');
        }
        if (is_float($value)) {
            return $this->formatNumber($value);
        }

        return Str::squish(str_replace(';', ' ', (string) ($value ?? '')));
    }

    private function numericText(mixed $value): string
    {
        $text = $this->cleanText($value);
        if (preg_match('/^\d+(?:[.,]\d+)?$/D', $text)) {
            return $this->formatNumber((float) str_replace(',', '.', $text));
        }

        return $text;
    }

    private function isNonnegativeNumber(string $value): bool
    {
        return preg_match('/^\d+(?:\.\d+)?$/D', $value) === 1;
    }

    private function dateText(mixed $value, bool $withTime): string
    {
        $output = $withTime ? 'd/m/Y H:i' : 'd/m/Y';
        if ($value instanceof DateTimeInterface) {
            return $value->format($output);
        }
        if (is_numeric($value) && (float) $value > 1000 && (float) $value < 2958466) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format($output);
            } catch (Throwable) {
                return $this->cleanText($value);
            }
        }
        $text = $this->cleanText($value);
        $text = preg_replace_callback('/\s+(a\.?\s*m\.?|p\.?\s*m\.?)$/iu',
            static fn (array $match): string => str_starts_with(strtolower($match[1]), 'p') ? ' PM' : ' AM', $text) ?? $text;
        if (preg_match('/^(\d{1,2}\/\d{1,2}\/(?:\d{4}|\d{2}))(?:\/|\s+)(?:h\s*:?\s*)?(\d{1,2}:\d{2})\s*(am|pm)$/iu', $text, $parts)) {
            $formatted = $parts[1].' '.$parts[2].' '.strtoupper($parts[3]);
            $year = explode('/', $parts[1])[2];
            $format = strlen($year) === 2 ? 'd/m/y h:i A' : 'd/m/Y h:i A';

            return $this->parseDate($formatted, [$format])?->format($output) ?? $text;
        }
        $formats = $withTime
            ? ['d/m/Y H:i', 'd-m-Y H:i', 'Y-m-d H:i', 'Y-m-d H:i:s', 'd/m/Y h:i A', 'd-m-Y h:i A', 'd/m/y h:i A']
            : ['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/Y H:i', 'Y-m-d H:i:s'];

        return $this->parseDate($text, $formats)?->format($output) ?? $text;
    }

    /** @param array<int, string> $formats */
    private function parseDate(string $text, array $formats): ?DateTimeImmutable
    {
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $text);
            $issues = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($issues === false || ($issues['warning_count'] === 0 && $issues['error_count'] === 0))) {
                return $date;
            }
        }

        return null;
    }

    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    private function normalizeHeader(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value))) ?? '');
    }

    private function monthName(int $month): string
    {
        return [1 => 'ENERO', 2 => 'FEBRERO', 3 => 'MARZO', 4 => 'ABRIL', 5 => 'MAYO', 6 => 'JUNIO',
            7 => 'JULIO', 8 => 'AGOSTO', 9 => 'SEPTIEMBRE', 10 => 'OCTUBRE', 11 => 'NOVIEMBRE', 12 => 'DICIEMBRE'][$month];
    }

    /** @return array{source_row: int, field_number: int, field_name: string, value: string, message: string, severity: string} */
    private function error(int $row, int $index, string $value, string $message): array
    {
        return ['source_row' => $row, 'field_number' => $index + 1, 'field_name' => self::FIELD_NAMES[$index],
            'value' => $value, 'message' => $message, 'severity' => 'error'];
    }

    /** @return array{source_row: int, field_number: int, field_name: string, value: string, message: string, severity: string} */
    private function warning(int $row, int $index, string $value, string $message): array
    {
        return [...$this->error($row, $index, $value, $message), 'severity' => 'warning'];
    }
}
