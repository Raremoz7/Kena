<?php

namespace App\Services\Photos\Faces;

/**
 * Roda scripts/faces/faces.py (InsightFace, só CPU) como um processo que fica
 * vivo durante a importação: o modelo carrega uma vez e cada foto custa só a
 * análise. Tudo acontece no nosso servidor, nenhuma foto sai do Kena.
 */
final class PythonFaceDetector implements FaceDetector
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(
        private readonly ?string $python,
        private readonly string $script,
    ) {}

    public function isAvailable(): bool
    {
        return filled($this->python) && is_executable((string) $this->python) && is_file($this->script);
    }

    public function detect(string $path, ?string $jpegOut = null): array
    {
        $this->start();

        $line = str_replace(["\t", "\n"], ' ', $path).($jpegOut !== null ? "\t".$jpegOut : '');
        if (@fwrite($this->pipes[0], $line."\n") === false) {
            $this->stop();
            throw new FaceDetectorException('O reconhecimento de rostos parou de responder.');
        }

        $row = $this->readJson();
        if (isset($row['error'])) {
            throw new FaceDetectorException('Não deu para analisar os rostos: '.$row['error']);
        }

        $faces = [];
        foreach ((array) ($row['faces'] ?? []) as $f) {
            if (! is_array($f) || ! is_array($f['box'] ?? null) || ! is_string($f['embedding'] ?? null)) {
                continue;
            }
            $box = array_map('floatval', array_values($f['box']));
            if (count($box) !== 4) {
                continue;
            }
            $faces[] = new DetectedFace(
                [$box[0], $box[1], $box[2], $box[3]],
                (float) ($f['score'] ?? 0),
                $f['embedding'],
                isset($f['sharpness']) ? (float) $f['sharpness'] : null,
            );
        }

        return $faces;
    }

    public function sharpness(string $path, array $boxes): array
    {
        if ($boxes === []) {
            return [];
        }
        $this->start();

        $line = '@sharp'."\t".str_replace(["\t", "\n"], ' ', $path)."\t".json_encode($boxes);
        if (@fwrite($this->pipes[0], $line."\n") === false) {
            $this->stop();
            throw new FaceDetectorException('O reconhecimento de rostos parou de responder.');
        }

        $row = $this->readJson();
        if (isset($row['error'])) {
            throw new FaceDetectorException('Não deu para medir a nitidez: '.$row['error']);
        }

        return array_map(
            fn ($v) => is_numeric($v) ? (float) $v : null,
            array_values((array) ($row['sharpness'] ?? [])),
        );
    }

    public function __destruct()
    {
        $this->stop();
    }

    private function start(): void
    {
        if ($this->process !== null) {
            return;
        }
        if (! $this->isAvailable()) {
            throw new FaceDetectorException('O reconhecimento de rostos não está instalado neste servidor.');
        }

        $process = proc_open(
            [(string) $this->python, $this->script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/faces.log'), 'a']],
            $pipes,
        );
        if (! is_resource($process)) {
            throw new FaceDetectorException('Não deu para iniciar o reconhecimento de rostos.');
        }

        $this->process = $process;
        $this->pipes = $pipes;

        $ready = $this->readJson();
        if (($ready['ready'] ?? false) !== true) {
            $this->stop();
            throw new FaceDetectorException('O reconhecimento de rostos não iniciou.');
        }
    }

    /** @return array<string, mixed> */
    private function readJson(): array
    {
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            $this->stop();
            throw new FaceDetectorException('O reconhecimento de rostos parou (veja storage/logs/faces.log).');
        }

        $row = json_decode($line, true);
        if (! is_array($row)) {
            throw new FaceDetectorException('Resposta inesperada do reconhecimento de rostos.');
        }

        return $row;
    }

    private function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];

        if ($this->process !== null) {
            proc_close($this->process);
            $this->process = null;
        }
    }
}
