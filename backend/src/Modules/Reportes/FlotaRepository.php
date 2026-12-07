<?php
declare(strict_types=1);

namespace Jatsa\Modules\Reportes;

use Jatsa\Core\Database;
use PDO;
use PDOStatement;

/** «Viajes y flota»: procedimientos de solo lectura con filtros opcionales (usp_Viajes_Abiertos, usp_Flota_*) sobre vw_ViajeResumen y fn_ViajesFiltrados. */
final class FlotaRepository implements RepositorioFlota
{
    private const FILTROS = '@codigoSucursal = :suc, @placa = :placa, @nombreTransportista = :transportista, @tipoEnvio = :tipo';

    public function viajesAbiertos(array $filtros): array
    {
        $sentencia = $this->ejecutar('EXEC dbo.usp_Viajes_Abiertos ' . self::FILTROS, $filtros);
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC) ?: ['enRuta' => 0, 'programados' => 0];

        return ['enRuta' => (int) $fila['enRuta'], 'programados' => (int) $fila['programados']];
    }

    public function terminados(array $filtros, string $desde, string $hasta): array
    {
        $sentencia = $this->ejecutar('EXEC dbo.usp_Flota_ViajesTerminados @desde = :desde, @hasta = :hasta, ' . self::FILTROS, $filtros, [':desde' => $desde, ':hasta' => $hasta]);
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC) ?: ['viajes' => 0, 'pesoKg' => 0, 'usoMedio' => null];

        return [
            'viajes' => (int) $fila['viajes'],
            'pesoKg' => number_format((float) $fila['pesoKg'], 2, '.', ''),
            'usoMedio' => $fila['usoMedio'] === null ? null : (float) $fila['usoMedio'],
        ];
    }

    public function transbordos(array $filtros, string $desde, string $hasta): array
    {
        $sentencia = $this->ejecutar('EXEC dbo.usp_Flota_Transbordos @desde = :desde, @hasta = :hasta, ' . self::FILTROS, $filtros, [':desde' => $desde, ':hasta' => $hasta]);
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC) ?: ['envios' => 0, 'conTransbordo' => 0];

        return ['envios' => (int) $fila['envios'], 'conTransbordo' => (int) $fila['conTransbordo']];
    }

    public function viajesEnRuta(array $filtros, string $hoy): array
    {
        $sentencia = $this->ejecutar('EXEC dbo.usp_Flota_ViajesEnRuta @hoy = :hoy, ' . self::FILTROS, $filtros, [':hoy' => $hoy]);

        return array_map(static fn (array $f): array => [
            'codigo' => trim((string) $f['codigoViaje']),
            'origen' => ['codigo' => trim((string) $f['origenCodigo']), 'nombre' => (string) $f['origenNombre']],
            'destino' => ['codigo' => trim((string) $f['destinoCodigo']), 'nombre' => (string) $f['destinoNombre']],
            'placa' => (string) $f['placa'],
            'transportista' => (string) $f['transportista'],
            'salida' => (string) $f['salida'],
            'horas' => $f['horas'] === null ? null : (int) $f['horas'],
        ], $sentencia->fetchAll(PDO::FETCH_ASSOC));
    }

    public function transportistas(array $filtros, string $desde, string $hasta): array
    {
        $sentencia = $this->ejecutar('EXEC dbo.usp_Flota_Transportistas @desde = :desde, @hasta = :hasta, ' . self::FILTROS, $filtros, [':desde' => $desde, ':hasta' => $hasta]);

        return array_map(static fn (array $f): array => [
            'transportista' => (string) $f['transportista'],
            'sucursalCodigo' => $f['sucursalCodigo'] === null ? null : trim((string) $f['sucursalCodigo']),
            'viajes' => (int) $f['viajes'],
            'pesoKg' => number_format((float) $f['pesoKg'], 2, '.', ''),
        ], $sentencia->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Prepara y ejecuta un procedimiento con los 4 filtros opcionales (NULL = sin filtro). Los filtros se enlazan como parámetros:
     * ya no se arma SQL con texto en PHP.
     * @param array<string, ?string> $filtros
     * @param array<string, string> $otros
     */
    private function ejecutar(string $sql, array $filtros, array $otros = []): PDOStatement
    {
        $sentencia = Database::conexion()->prepare($sql);
        foreach ($otros as $nombre => $valor) {
            $sentencia->bindValue($nombre, $valor, PDO::PARAM_STR);
        }
        foreach ([':suc' => 'sucursal', ':placa' => 'placa', ':transportista' => 'transportista', ':tipo' => 'tipoEnvio'] as $nombre => $clave) {
            $valor = $filtros[$clave] ?? null;
            $sentencia->bindValue($nombre, $valor, $valor === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        }
        $sentencia->execute();

        return $sentencia;
    }
}
