<?php
declare(strict_types=1);

namespace Jatsa\Core;

final class Response
{
    /** @param array<string, string> $cabeceras */
    private function __construct(
        private readonly int $estado,
        private readonly ?string $cuerpo,
        private readonly array $cabeceras = [],
    ) {
    }

    public static function exito(mixed $datos, int $estado = 200): self
    {
        return self::json(['data' => $datos], $estado);
    }

    /**
     * @param array<string, string> $cabeceras
     * @param array<string, string> $campos
     */
    public static function error(string $codigo, string $mensaje, int $estado, array $cabeceras = [], array $campos = []): self
    {
        $error = ['codigo' => $codigo, 'mensaje' => $mensaje];
        if ($campos !== []) {
            $error['campos'] = $campos;
        }

        return self::json(['error' => $error], $estado, $cabeceras);
    }

    /** Descarga de un archivo generado (no JSON). El nombre lo fija el servidor, nunca la petición. */
    public static function archivo(string $contenido, string $tipo, string $nombre): self
    {
        return new self(200, $contenido, [
            'Content-Type' => $tipo,
            'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
            'Content-Length' => (string) strlen($contenido),
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function vacia(int $estado = 204): self
    {
        return new self($estado, null);
    }

    /** @param array<string, string> $cabeceras */
    private static function json(mixed $contenido, int $estado, array $cabeceras = []): self
    {
        $cuerpo = json_encode($contenido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return new self($estado, $cuerpo === false ? '{}' : $cuerpo, $cabeceras + [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    public function enviar(): void
    {
        http_response_code($this->estado);
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');

        foreach ($this->cabeceras as $nombre => $valor) {
            header($nombre . ': ' . $valor);
        }

        if ($this->cuerpo !== null) {
            // Por bloques y con flush: de una sola vez, el servidor de desarrollo de PHP en Windows cortaba
            // a veces las descargas grandes (ZIP de Power BI) antes de enviar el Content-Length completo.
            foreach (str_split($this->cuerpo, 8192) as $bloque) {
                echo $bloque;
                flush();
            }
        }
    }
}
