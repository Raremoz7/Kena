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
}
