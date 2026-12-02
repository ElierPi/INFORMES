<?php

namespace App\Services\Resolucion1604\FamiliarColombia;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

final class Resolucion1604FamiliarCorrectionService
{
    public function __construct(private readonly Resolucion1604FamiliarExcelReader $reader) {}

    /**
     * @param  array{contract?: string, records?: array<int, array{line: int|string, field: int|string, value: string}>}  $confirmedChanges
     * @return array<string, mixed>
     */
    public function correct(string $txtPath, string $errorsPath, string $originalName, string $outputDirectory, array $confirmedChanges = []): array
    {
        if (! is_file($txtPath) || ! is_file($errorsPath)) {
            throw new RuntimeException('No se encontró el TXT original o el archivo de errores.');
        }
        $raw = file_get_contents($txtPath);
        $errorsRaw = file_get_contents($errorsPath);
        if ($raw === false || $raw === '' || $errorsRaw === false) {
            throw new RuntimeException('No fue posible leer los archivos o el TXT original está vacío.');
        }
        $lines = preg_split('/\r\n|\n|\r/', $this->toUtf8($raw)) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            throw new RuntimeException('El TXT original no contiene registros procesables.');
        }

        $changes = Validator::make($confirmedChanges, [
            'contract' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/D'],
            'records' => ['sometimes', 'array', 'max:2000'],
            'records.*' => ['array:line,field,value'],
            'records.*.line' => ['required', 'integer', 'min:1', 'max:'.count($lines)],
            'records.*.field' => ['required', 'integer', 'between:1,39'],
            'records.*.value' => ['present', 'string', 'max:1000', 'not_regex:/[;\r\n\x00]/'],
        ], [
            'contract.regex' => 'El contrato confirmado solo admite letras, números y guiones.',
            'records.*.line.max' => 'La línea indicada no existe en el TXT original.',
            'records.*.field.between' => 'Selecciona uno de los 39 campos del informe.',
            'records.*.value.not_regex' => 'El valor confirmado no puede contener punto y coma ni saltos de línea.',
        ])->validate();
        $overrides = [];
        foreach ($changes['records'] ?? [] as $change) {
            $lineNumber = (int) $change['line'];
            $fieldIndex = (int) $change['field'] - 1;
            if (isset($overrides[$lineNumber][$fieldIndex])) {
                throw new RuntimeException('Hay más de una corrección para la misma línea y campo.');
            }
            $overrides[$lineNumber][$fieldIndex] = $change['value'];
        }
        $portalErrors = $this->parsePortalErrors($this->toUtf8($errorsRaw));
        if ($portalErrors === []) {
            throw new RuntimeException('No se encontraron errores reconocibles en el archivo de errores.');
        }
        $costRejections = [];
        foreach ($portalErrors as $portalError) {
            if ($portalError['field'] === 28 && $portalError['kind'] === 'cost') {
                $costRejections[$portalError['line']] = true;
            }
        }

        $audit = [];
        $manual = [];
        $corrected = [];
        $records = [];
        $localErrors = [];
        foreach ($lines as $index => $line) {
            $fields = explode(';', $line);
            if (count($fields) !== Resolucion1604FamiliarExcelReader::FIELD_COUNT) {
                throw new RuntimeException('La línea '.($index + 1).' no contiene los 39 campos esperados de la Resolución 1604.');
            }
            $original = $fields;
            if (($changes['contract'] ?? '') !== '') {
                $fields[36] = $changes['contract'];
            }
            foreach ($overrides[$index + 1] ?? [] as $fieldIndex => $value) {
                $fields[$fieldIndex] = $value;
            }
            foreach ($fields as $fieldIndex => $value) {
                if ($value !== $original[$fieldIndex]) {
                    $audit[] = $this->auditItem($index + 1, $fields, 'DATO_CONFIRMADO', $fieldIndex,
                        'Dato confirmado aplicado: '.$original[$fieldIndex].' → '.$value.'. Debe validarse en el próximo cargue.');
                }
            }
            $result = $this->reader->normalize($fields, $index + 1);
            if (isset($costRejections[$index + 1])) {
                $record = $result['values'];
                $invalidFields = array_column($result['errors'], 'field_number');
                if (is_numeric($record[20]) && is_numeric($record[24]) && ctype_digit($record[27])
                    && ! array_intersect([21, 25, 28], $invalidFields)) {
                    $total = ((float) $record[20] - (float) $record[24]) * (int) $record[27];
                    if ($total >= 0 && floor($total) === $total && $total <= PHP_INT_MAX) {
                        $record[28] = number_format($total, 0, '.', '');
                        if ($record[28] !== $result['values'][28]) {
                            $audit[] = $this->auditItem($index + 1, $record, 'RECALCULADO', 28,
                                'COSTO_TOTAL: '.$result['values'][28].' → '.$record[28].'. (Cantidad prescrita - pendiente) × costo unitario.');
                        }
                        $revalidated = $this->reader->normalize($record, $index + 1);
                        $result['values'] = $revalidated['values'];
                        $result['errors'] = $revalidated['errors'];
                    }
                }
            }
            $records[] = ['source_row' => $index + 1, 'values' => $result['values']];
            $corrected[] = implode(';', $result['values']);
            foreach ($result['warnings'] as $warning) {
                $audit[] = [
                    'line' => $index + 1, 'action' => 'NORMALIZADA', 'field' => $warning['field_name'],
                    'cum' => $result['values'][14], 'document_type' => $result['values'][4],
                    'document' => $result['values'][5], 'patient' => $result['values'][6],
                    'technology' => $result['values'][13], 'formula' => $result['values'][11],
                    'message' => $warning['field_name'].': '.$warning['message'],
                ];
            }
            array_push($localErrors, ...$result['errors']);
        }

        array_push($localErrors, ...$this->reader->validatePresentationsAcrossRecords($records));
        $manualByField = [];
        foreach ($localErrors as $error) {
            $lineNumber = $error['source_row'];
            $manual[] = $this->buildManualItem($lineNumber, $error['field_name'].': '.$error['message'],
                'Completa o confirma este dato y vuelve a analizar.', $lines[$lineNumber - 1], $error['field_number'] - 1,
                $records[$lineNumber - 1]['values']);
            $manualByField[$lineNumber][$error['field_number'] - 1] = array_key_last($manual);
        }
        foreach ($portalErrors as $portalError) {
            $lineNumber = $portalError['line'];
            $sourceLine = $lines[$lineNumber - 1] ?? null;
            $field = $portalError['field'];
            $record = $records[$lineNumber - 1]['values'] ?? null;
            $related = $field === null ? [] : [$field];
            if ($field === 5) {
                $related = [4, 5];
            } elseif ($portalError['kind'] === 'dates') {
                $related = [21, 22];
            }
            $existing = null;
            foreach ($related as $relatedField) {
                if (isset($manualByField[$lineNumber][$relatedField])) {
                    $existing = $manualByField[$lineNumber][$relatedField];
                    break;
                }
            }
            if ($existing !== null) {
                $manual[$existing]['message'] .= ' Portal: '.$portalError['message'];

                continue;
            }
            if ($sourceLine !== null && $record !== null && $field !== null) {
                $originalFields = explode(';', $sourceLine);
                $changed = false;
                foreach ($related as $relatedField) {
                    $changed = $changed || $originalFields[$relatedField] !== $record[$relatedField];
                }
                $resolvedCost = $portalError['kind'] === 'cost' && $field === 28 && is_numeric($record[20]) && is_numeric($record[24]) && is_numeric($record[27])
                    && (float) $record[28] === ((float) $record[20] - (float) $record[24]) * (float) $record[27];
                $confirmed = false;
                foreach ($related as $relatedField) {
                    $confirmed = $confirmed || array_key_exists($relatedField, $overrides[$lineNumber] ?? []);
                }
                $confirmed = $confirmed || ($field === 36 && ($changes['contract'] ?? '') !== '');
                if ($resolvedCost || ($changed && in_array($portalError['kind'], ['format', 'dates', 'database'], true)
                    && ($portalError['kind'] !== 'database' || $confirmed))) {
                    $audit[] = $this->auditItem($lineNumber, $record, 'RECHAZO_ATENDIDO', $field,
                        $portalError['message'].'. Se aplicó la corrección; valida nuevamente en Familiar.');

                    continue;
                }
            }
            $manual[] = $this->buildManualItem($lineNumber, $portalError['message'],
                $sourceLine === null ? 'La línea indicada no existe en el TXT original.' : $this->reviewReason($field),
                $sourceLine, $field, $record);
            if ($field !== null) {
                $manualByField[$lineNumber][$field] = array_key_last($manual);
            }
        }
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException('No fue posible crear la carpeta de salida.');
        }
        $safeName = basename($originalName);
        if (strtolower(pathinfo($safeName, PATHINFO_EXTENSION)) !== 'txt') {
            $safeName .= '.txt';
        }
        $outputPath = rtrim($outputDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$safeName;
        if (is_file($outputPath) && realpath($outputPath) === realpath($txtPath)) {
            throw new RuntimeException('La salida debe guardarse en una ubicación distinta del TXT original.');
        }
        $content = mb_convert_encoding(implode("\r\n", $corrected), 'Windows-1252', 'UTF-8');
        if (file_put_contents($outputPath, $content) === false) {
            throw new RuntimeException('No fue posible guardar el TXT corregido.');
        }

        return [
            'success' => $manual === [], 'txt_path' => $outputPath, 'txt_name' => $safeName,
            'original_records' => count($lines), 'final_records' => count($corrected), 'excluded_records' => 0,
            'automatic_corrections' => count($audit), 'manual_count' => count($manual),
            'audit' => $audit, 'manual' => $manual, 'encoding' => 'Windows-1252', 'requires_portal_validation' => true,
        ];
    }

    /** @return array<int, array{line: int, message: string, field: ?int, kind: string}> */
    private function parsePortalErrors(string $text): array
    {
        $errors = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if (! preg_match('/Error\s+l[ií]nea\s+(\d+)\s*-->\s*(.+)$/iu', trim($line), $match)) {
                continue;
            }
            foreach (explode(';', $match[2]) as $message) {
                $message = trim($message);
                if ($message === '') {
                    continue;
                }
                $normalized = Str::upper(Str::ascii($message));
                $field = null;
                $kind = match (true) {
                    str_contains($normalized, 'NO EXISTE') => 'database',
                    str_contains($normalized, 'NO CUMPLE CON EL FORMATO'), str_contains($normalized, 'NO PUEDE ESTAR VACIO') => 'format',
                    default => 'unknown',
                };
                if (preg_match('/CAMPO\s+([A-Z_]+)/', $normalized, $fieldMatch)) {
                    $index = array_search($fieldMatch[1], Resolucion1604FamiliarExcelReader::FIELD_NAMES, true);
                    $field = $index === false ? null : $index;
                } elseif (str_contains($normalized, 'CONTRATO')) {
                    $field = 36;
                } elseif (str_contains($normalized, 'AFILIADO')) {
                    $field = 5;
                } elseif (str_contains($normalized, 'FECHA') && str_contains($normalized, 'ENTREGA') && str_contains($normalized, 'MAYOR')) {
                    $field = 22;
                    $kind = 'dates';
                }
                if ($field === 28 && str_contains($normalized, 'CANTIDAD ENTREGADA') && str_contains($normalized, 'COSTO UNITARIO')) {
                    $kind = 'cost';
                }
                $errors[] = ['line' => (int) $match[1], 'message' => $message, 'field' => $field, 'kind' => $kind];
            }
        }

        return array_values(array_unique($errors, SORT_REGULAR));
    }

    private function reviewReason(?int $field): string
    {
        return match ($field) {
            5 => 'Confirma el tipo y número de documento con la base de afiliados de Familiar.',
            9 => 'Confirma el diagnóstico principal de la fórmula; no se elige uno de varios diagnósticos automáticamente.',
            14 => 'Verifica el CUM completo del producto y su registro en Familiar. Se conserva el registro.',
            16 => 'Confirma el código de la presentación exacta en el anexo; cápsula e inhalador pueden ser ambiguos.',
            21, 22, 23, 30 => 'Confirma la fecha real; después se recalcularán las horas y los días.',
            28 => 'Confirma cantidades y costo unitario para recalcular el costo total.',
            32 => 'Completa el registro real del profesional que prescribió.',
            36 => 'Confirma el número exacto del contrato registrado para esta IPS en Familiar.',
            default => 'El rechazo del portal requiere revisión antes de un nuevo cargue.',
        };
    }

    /** @param array<int, string> $record
     * @return array<string, mixed>
     */
    private function auditItem(int $line, array $record, string $action, int $field, string $message): array
    {
        return ['line' => $line, 'action' => $action, 'field' => Resolucion1604FamiliarExcelReader::FIELD_NAMES[$field],
            'cum' => $record[14], 'document_type' => $record[4], 'document' => $record[5], 'patient' => $record[6],
            'technology' => $record[13], 'formula' => $record[11], 'message' => $message];
    }

    /** @return array<string, mixed> */
    private function buildManualItem(int $lineNumber, string $message, string $reason, ?string $sourceLine, ?int $field = null, ?array $correctedRecord = null): array
    {
        $fields = is_string($sourceLine) ? explode(';', $sourceLine) : [];
        $record = [];
        foreach (Resolucion1604FamiliarExcelReader::FIELD_NAMES as $index => $fieldName) {
            $record[$fieldName] = trim((string) ($fields[$index] ?? ''));
        }

        return [
            'line' => $lineNumber, 'message' => $message, 'reason' => $reason,
            'document_type' => $record['TIPO_DOCUMENTO'], 'document' => $record['NUMERO_DOCUMENTO'],
            'patient' => $record['NOMBRE_AFILIADO'], 'technology' => $record['NOMBRE_TECNOLOGIA'],
            'cum' => $record['CUM'], 'formula' => $record['NRO_FORMULA'], 'nit' => $record['NIT'],
            'contract' => $record['NUMERO_CONTRATO'], 'source_line' => $sourceLine, 'record' => $record,
            'field_number' => $field === null ? null : $field + 1,
            'field_name' => $field === null ? null : Resolucion1604FamiliarExcelReader::FIELD_NAMES[$field],
            'current_value' => $field === null ? null : ($correctedRecord[$field] ?? $fields[$field] ?? ''),
        ];
    }

    private function toUtf8(string $raw): string
    {
        $text = mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');

        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }
}
