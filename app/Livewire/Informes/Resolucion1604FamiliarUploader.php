<?php

namespace App\Livewire\Informes;

use App\Services\Resolucion1604\FamiliarColombia\Resolucion1604FamiliarExcelReader;
use App\Services\Resolucion1604\FamiliarColombia\Resolucion1604FamiliarExporter;
use App\Support\Livewire\HandlesTemporaryUploads;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class Resolucion1604FamiliarUploader extends Component
{
    use HandlesTemporaryUploads;
    use WithFileUploads;

    public $archivo = null;

    public string $periodo = '';

    public bool $procesando = false;

    public bool $generado = false;

    public ?string $mensaje = null;

    public ?string $error = null;

    public array $resumen = [];

    public array $erroresValidacion = [];

    public array $advertencias = [];

    #[Locked]
    public ?string $txtPath = null;

    public ?string $txtName = null;

    public ?string $hoja = null;

    public ?string $archivoNombre = null;

    #[Locked]
    public ?string $erroresPath = null;

    public ?string $erroresName = null;

    public function mount(): void
    {
        $this->periodo = now()->subMonthNoOverflow()->format('Y-m');
    }

    protected function rules(): array
    {
        // Extensión y tamaño se validan manualmente después de confirmar que
        // el archivo temporal de Livewire todavía existe.
        return [
            'archivo' => ['required'],
            'periodo' => ['required', 'date_format:Y-m'],
        ];
    }

    public function generar(Resolucion1604FamiliarExporter $exporter): void
    {
        $this->procesando = true;
        $this->error = null;
        $this->mensaje = 'Procesando el archivo...';
        $this->limpiarResultado();

        try {
            $this->archivoNombre = $this->archivo?->getClientOriginalName();
            $this->validateOnly('periodo');

            $folder = 'uploads/resolucion1604-familiar/'.Str::uuid();
            $stablePath = $this->stabilizeUpload(
                upload: $this->archivo,
                extensions: ['xlsx', 'xls'],
                maxBytes: 30 * 1024 * 1024,
                folder: $folder,
                baseName: 'entrada'
            );

            $result = $exporter->export($stablePath, $this->periodo);
            $validation = $result['validation'] ?? [];
            $this->erroresValidacion = is_array($validation['errors'] ?? null) ? $validation['errors'] : [];
            $this->advertencias = is_array($validation['warnings'] ?? null) ? $validation['warnings'] : [];
            $statistics = is_array($validation['statistics'] ?? null) ? $validation['statistics'] : [];
            $this->hoja = (string) ($result['sheet_name'] ?? '');

            $this->resumen = [
                'registros' => (int) ($statistics['records_count'] ?? 0),
                'validos' => (int) ($statistics['valid_records_count'] ?? 0),
                'invalidos' => (int) ($statistics['invalid_records_count'] ?? 0),
                'errores' => (int) ($statistics['errors_count'] ?? 0),
                'advertencias' => (int) ($statistics['warnings_count'] ?? 0),
                'correcciones' => (int) ($statistics['auto_corrections_count'] ?? 0),
            ];

            if (! ($result['success'] ?? false)) {
                $this->error = 'El Excel contiene datos faltantes o inválidos según la guía. Revisa las filas indicadas antes de generar el TXT.';
                $this->mensaje = null;
                $this->guardarReporteValidacion($validation['records'] ?? []);

                return;
            }

            $this->txtPath = (string) $result['txt_path'];
            $this->txtName = (string) $result['txt_name'];
            $this->generado = true;
            $this->mensaje = 'El TXT de la Resolución 1604 fue generado correctamente con 39 campos.';
            if ($this->advertencias !== []) {
                $this->guardarReporteValidacion();
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'No fue posible procesar el archivo: '.$exception->getMessage();
            $this->mensaje = null;
            if ($this->erroresPath === null) {
                try {
                    $this->guardarReporteValidacion();
                } catch (Throwable $reportException) {
                    report($reportException);
                    $this->error .= ' No fue posible guardar el reporte de errores.';
                }
            }
        } finally {
            if (isset($folder)) {
                Storage::disk('local')->deleteDirectory($folder);
            }

            $this->procesando = false;
        }
    }

    public function descargarTxt()
    {
        if (! $this->generado || ! is_string($this->txtPath) || ! is_file($this->txtPath)) {
            $this->error = 'El TXT ya no está disponible. Genera nuevamente el informe.';

            return null;
        }

        return response()->download(
            $this->txtPath,
            $this->txtName ?: basename($this->txtPath),
            ['Content-Type' => 'text/plain; charset=Windows-1252']
        );
    }

    public function descargarErrores(): ?BinaryFileResponse
    {
        if (! is_string($this->erroresPath) || ! is_file($this->erroresPath)) {
            $this->error = 'El reporte de errores ya no está disponible. Valida nuevamente el Excel.';

            return null;
        }

        return response()->download(
            $this->erroresPath,
            $this->erroresName ?: basename($this->erroresPath),
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /** @param array<int, array{source_row: int, values: array<int, string>, original_values?: array<int, string>}> $records */
    private function guardarReporteValidacion(array $records = []): void
    {
        $lines = [
            'RESOLUCION 1604 - FAMILIAR COLOMBIA',
            'REPORTE DE ERRORES Y VALIDACION DEL EXCEL',
            'Generado: '.now()->format('Y-m-d H:i:s'),
            'Archivo: '.($this->archivoNombre ?? 'No disponible'),
            'Periodo: '.$this->periodo,
            'Hoja: '.($this->hoja ?: 'No se pudo identificar'),
            'Estado: '.($this->generado ? 'TXT generado' : 'TXT no generado: requiere revision'),
            'Registros: '.($this->resumen['registros'] ?? 0),
            'Registros invalidos: '.($this->resumen['invalidos'] ?? 0),
            'Errores: '.count($this->erroresValidacion),
            'Advertencias y correcciones: '.count($this->advertencias),
            '',
            'Resultado: '.($this->error ?? $this->mensaje ?? ''),
            '',
            'ERRORES QUE REQUIEREN REVISION',
        ];
        foreach ($this->erroresValidacion as $item) {
            $lines[] = 'Fila '.data_get($item, 'source_row', '—').' | Campo '.data_get($item, 'field_number', '—').' '.data_get($item, 'field_name', '');
            $lines[] = 'Valor: '.data_get($item, 'value', '');
            $lines[] = 'Detalle: '.data_get($item, 'message', '');
            $lines[] = '';
        }
        if ($this->erroresValidacion === []) {
            $lines[] = $this->error !== null ? 'El procesamiento se detuvo antes de obtener el detalle por fila.' : 'Sin errores de validacion.';
        }
        $lines[] = '';
        $lines[] = 'ADVERTENCIAS Y CORRECCIONES APLICADAS';
        foreach ($this->advertencias as $item) {
            $lines[] = 'Fila '.data_get($item, 'source_row', '—').' | '.data_get($item, 'field_name', '');
            $lines[] = 'Valor recibido: '.data_get($item, 'value', '');
            $lines[] = 'Detalle: '.data_get($item, 'message', '');
            $lines[] = '';
        }
        $lines[] = '';
        $lines[] = 'CONTEXTO DE LAS FILAS CON ERRORES - 39 CAMPOS';
        foreach ($records as $record) {
            $lines[] = '';
            $lines[] = 'FILA EXCEL: '.$record['source_row'];
            foreach (Resolucion1604FamiliarExcelReader::FIELD_NAMES as $index => $field) {
                $lines[] = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT).' '.$field
                    .' | Original: '.($record['original_values'][$index] ?? '')
                    .' | Normalizado: '.($record['values'][$index] ?? '');
            }
        }

        $fileName = 'ERRORES_1604_FAMILIAR_'.now()->format('Ymd_His').'.txt';
        $relativePath = 'reports/resolucion1604-familiar-validacion/'.Str::uuid().'/'.$fileName;
        if (! Storage::disk('local')->put($relativePath, "\xEF\xBB\xBF".implode("\r\n", $lines))) {
            throw new RuntimeException('No fue posible guardar el reporte de errores.');
        }
        $this->erroresPath = Storage::disk('local')->path($relativePath);
        $this->erroresName = $fileName;
    }

    public function reiniciar(): void
    {
        $this->reset(['archivo', 'procesando', 'generado', 'mensaje', 'error', 'resumen', 'erroresValidacion', 'advertencias', 'txtPath', 'txtName', 'hoja', 'archivoNombre', 'erroresPath', 'erroresName']);
        $this->periodo = now()->subMonthNoOverflow()->format('Y-m');
        $this->resetValidation();
    }

    private function limpiarResultado(): void
    {
        $this->generado = false;
        $this->resumen = [];
        $this->erroresValidacion = [];
        $this->advertencias = [];
        $this->txtPath = null;
        $this->txtName = null;
        $this->hoja = null;
        $this->archivoNombre = null;
        $this->erroresPath = null;
        $this->erroresName = null;
    }

    public function render()
    {
        return view('livewire.informes.resolucion1604-familiar-uploader');
    }
}
