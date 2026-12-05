<?php

namespace App\Services\Photos\Faces;

/** Acha rostos numa imagem e devolve a assinatura de cada um. */
interface FaceDetector
{
    public function isAvailable(): bool;

    /**
     * @param  string|null  $jpegOut  grava ali uma cópia JPEG já girada (para abrir HEIC no GD)
     * @return list<DetectedFace>
     *
     * @throws FaceDetectorException
     */
    public function detect(string $path, ?string $jpegOut = null): array;

    /**
     * Nitidez do recorte de cada caixa (x, y, w, h em fração da imagem), sem reconhecer
     * nada de novo. Nulo para caixa pequena demais para medir.
     *
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>  $boxes
     * @return list<float|null>
     *
     * @throws FaceDetectorException
     */
    public function sharpness(string $path, array $boxes): array;
}
