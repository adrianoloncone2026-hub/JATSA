<?php
declare(strict_types=1);

namespace Jatsa\Modules\Reportes;

use Jatsa\Core\Database;
use PDO;

/** Resumen del Gerente: procedimientos de solo lectura con parámetro opcional de sucursal (usp_Resumen_*, usp_Viajes_Abiertos). */
final class ResumenRepository implements RepositorioResumen
{
    public function enviosDelPeriodo(string $desde, string $hasta, ?string $sucursal, string $limiteAntiguedad): array
    {
        $sentencia = Database::conexion()->prepare(
            'EXEC dbo.usp_Resumen_EnviosPorEstado @desde = :desde, @hasta = :hasta, @limiteAntiguedad = :limite, @codigoSucursal = :suc',
        );
        $sentencia->bindValue(':desde', $desde, PDO::PARAM_STR);
        $sentencia->bindValue(':hasta', $hasta, PDO::PARAM_STR);
        $sentencia->bindValue(':limite', $limiteAntiguedad, PDO::PARAM_STR);
        $sentencia->bindValue(':suc', $sucursal, $sucursal === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $sentencia->execute();

        $porEstado = [];
        $antiguos = 0;
        foreach ($sentencia->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porEstado[(string) $fila['estadoEnvio']] = (int) $fila['cantidad'];
            $antiguos += (int) $fila['antiguos'];
        }

        return ['porEstado' => $porEstado, 'antiguos' => $antiguos];
    }

    public function cobradoDelPeriodo(string $desde, string $hasta, ?string $sucursal): string
    {
        $sentencia = Database::conexion()->prepare('EXEC dbo.usp_Resumen_Cobrado @desde = :desde, @hasta = :hasta, @codigoSucursal = :suc');
        $sentencia->bindValue(':desde', $desde, PDO::PARAM_STR);
        $sentencia->bindValue(':hasta', $hasta, PDO::PARAM_STR);
        $sentencia->bindValue(':suc', $sucursal, $sucursal === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $sentencia->execute();

        return number_format((float) $sentencia->fetchColumn(), 2, '.', '');
    }

    public function viajesAbiertos(?string $sucursal): array
    {
        $sentencia = Database::conexion()->prepare('EXEC dbo.usp_Viajes_Abiertos @codigoSucursal = :suc');
        $sentencia->bindValue(':suc', $sucursal, $sucursal === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $sentencia->execute();
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC) ?: ['enRuta' => 0, 'programados' => 0];

        return ['enRuta' => (int) $fila['enRuta'], 'programados' => (int) $fila['programados']];
    }
}
