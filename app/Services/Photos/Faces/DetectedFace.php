<?php

namespace App\Services\Photos\Faces;

/** Rosto achado: caixa em fração da imagem (canto superior esquerdo), confiança e assinatura. */
final readonly class DetectedFace
{
    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box  x, y, w, h
     * @param  string  $embedding  base64 de 512 float32 normalizados
     */
    public function __construct(
        public array $box,
        public float $score,
        public string $embedding,
        public ?float $sharpness = null,
    ) {}

    public function area(): float
    {
        return $this->box[2] * $this->box[3];
    }

    /**
     * Região no formato do recorte de rosto (centro e tamanho).
     *
     * @return array{x: float, y: float, w: float, h: float}
     */
    public function region(): array
    {
        return [
            'x' => $this->box[0] + $this->box[2] / 2,
            'y' => $this->box[1] + $this->box[3] / 2,
            'w' => $this->box[2],
            'h' => $this->box[3],
        ];
    }
}
