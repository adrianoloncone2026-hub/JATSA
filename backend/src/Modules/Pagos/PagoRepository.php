<?php
declare(strict_types=1);

namespace Jatsa\Modules\Pagos;

use Jatsa\Core\Database;
use Jatsa\Shared\HttpException;
use Jatsa\Shared\Tarifas;
use PDO;
use PDOException;
use Throwable;

/** Lee y escribe Pago con los nombres del script SQL definitivo. Siempre con parámetros. */
final class PagoRepository implements RepositorioPagos
{
    private const COLUMNAS = 'p.idPago, p.fechaHoraPago, p.monto, p.metodoPago, p.pagadoPor, p.estadoPago, p.idSucursal,
               e.codigoSeguimiento, s.codigoSucursal AS sucursalCodigo, s.nombre AS sucursalNombre,
               CASE WHEN e.estadoEnvio <> \'ANULADO\' AND t.importe > t.pagado THEN 1 ELSE 0 END AS saldoPendiente';

    private const ORIGEN = 'FROM Pago AS p
        INNER JOIN Envio AS e ON e.idEnvio = p.idEnvio
        INNER JOIN Sucursal AS s ON s.idSucursal = p.idSucursal
        INNER JOIN vw_EnvioTotales AS t ON t.idEnvio = e.idEnvio';

    private const DE_PERSONA = <<<'SQL'
        INNER JOIN Reserva AS r ON r.idReserva = e.idReserva
        WHERE (p.pagadoPor = 'REMITENTE' AND r.idPersonaRemitente = :remitente)
           OR (p.pagadoPor = 'DESTINATARIO' AND r.idPersonaDestinatario = :destinatario)
        SQL;

    public function buscarEnvioParaCobro(string $codigoSeguimiento): ?array
    {
        $pdo = Database::conexion();
        $sentencia = $pdo->prepare(
            'SELECT e.idEnvio, e.codigoSeguimiento, e.estadoEnvio, r.idSucursalOrigen, r.idSucursalDestino,
                    so.codigoSucursal AS origenCodigo, so.nombre AS origenNombre,
                    sd.codigoSucursal AS destinoCodigo, sd.nombre AS destinoNombre,
                    pr.nombreCompleto AS remitenteNombre, pd.nombreCompleto AS destinatarioNombre,
                    t.importe, t.pagado
             FROM Envio AS e
             INNER JOIN Reserva AS r ON r.idReserva = e.idReserva
             INNER JOIN Persona AS pr ON pr.idPersona = r.idPersonaRemitente
             INNER JOIN Persona AS pd ON pd.idPersona = r.idPersonaDestinatario
             INNER JOIN Sucursal AS so ON so.idSucursal = r.idSucursalOrigen
             INNER JOIN Sucursal AS sd ON sd.idSucursal = r.idSucursalDestino
             INNER JOIN vw_EnvioTotales AS t ON t.idEnvio = e.idEnvio
             WHERE e.codigoSeguimiento = :codigo',
        );
        $sentencia->bindValue(':codigo', $codigoSeguimiento, PDO::PARAM_STR);
        $sentencia->execute();
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC);
        $sentencia->closeCursor();
        if ($fila === false) {
            return null;
        }

        $pagos = $pdo->prepare('SELECT ' . self::COLUMNAS . ' ' . self::ORIGEN . ' WHERE p.idEnvio = :envio ORDER BY p.fechaHoraPago DESC, p.idPago DESC');
        $pagos->bindValue(':envio', (int) $fila['idEnvio'], PDO::PARAM_INT);
        $pagos->execute();

        return [
            'codigoSeguimiento' => (string) $fila['codigoSeguimiento'],
            'estado' => (string) $fila['estadoEnvio'],
            'idSucursalOrigen' => (int) $fila['idSucursalOrigen'],
            'idSucursalDestino' => (int) $fila['idSucursalDestino'],
            'origen' => ['codigo' => (string) $fila['origenCodigo'], 'nombre' => (string) $fila['origenNombre']],
            'destino' => ['codigo' => (string) $fila['destinoCodigo'], 'nombre' => (string) $fila['destinoNombre']],
            'remitente' => (string) $fila['remitenteNombre'],
            'destinatario' => (string) $fila['destinatarioNombre'],
            'importe' => (string) $fila['importe'],
            'pagado' => (string) $fila['pagado'],
            'pagos' => array_map([self::class, 'aPago'], $pagos->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    /**
     * Registra un pago con usp_Pago_Registrar. El PROCEDIMIENTO es dueño de la transacción (BEGIN/COMMIT/ROLLBACK): aquí no hay
     * transacción abierta. Devuelve el idPago, o null si el envío no existe o no es de la sucursal.
     */
    public function registrar(string $codigoSeguimiento, int $idSucursal, string $monto, string $metodoPago, string $pagadoPor): ?int
    {
        $sentencia = Database::conexion()->prepare(
            'EXEC dbo.usp_Pago_Registrar @codigoSeguimiento = :codigo, @idSucursal = :sucursal, @monto = :monto,
                    @metodoPago = :metodo, @pagadoPor = :pagadoPor, @idPago = :idPago',
        );
        $sentencia->bindValue(':codigo', $codigoSeguimiento, PDO::PARAM_STR);
        $sentencia->bindValue(':sucursal', $idSucursal, PDO::PARAM_INT);
        $sentencia->bindValue(':monto', $monto, PDO::PARAM_STR);
        $sentencia->bindValue(':metodo', $metodoPago, PDO::PARAM_STR);
        $sentencia->bindValue(':pagadoPor', $pagadoPor, PDO::PARAM_STR);
        $idPago = 0;
        $sentencia->bindParam(':idPago', $idPago, PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT, 4);
        try {
            $sentencia->execute();
        } catch (PDOException $excepcion) {
            if ((int) ($excepcion->errorInfo[1] ?? 0) === 50101) {
                return null;
            }
            throw self::traducir($excepcion);
        }

        return (int) $idPago;
    }

    public function buscarPago(int $idPago): ?array
    {
        $sentencia = Database::conexion()->prepare('SELECT ' . self::COLUMNAS . ' ' . self::ORIGEN . ' WHERE p.idPago = :id');
        $sentencia->bindValue(':id', $idPago, PDO::PARAM_INT);
        $sentencia->execute();
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC);
        $sentencia->closeCursor();

        return $fila === false ? null : self::aPago($fila);
    }

    /** Anula un pago con usp_Pago_Anular (dueño de la transacción: el procedimiento). null = no existe o es de otra sucursal; false = ya estaba anulado. */
    public function anular(int $idPago, int $idSucursal): ?bool
    {
        $sentencia = Database::conexion()->prepare('EXEC dbo.usp_Pago_Anular @idPago = :id, @idSucursal = :sucursal');
        $sentencia->bindValue(':id', $idPago, PDO::PARAM_INT);
        $sentencia->bindValue(':sucursal', $idSucursal, PDO::PARAM_INT);
        try {
            $sentencia->execute();
        } catch (PDOException $excepcion) {
            return match ((int) ($excepcion->errorInfo[1] ?? 0)) {
                50201 => null,
                50202 => false,
                default => throw self::traducir($excepcion),
            };
        }

        return true;
    }

    public function listarDeSucursal(int $idSucursal, int $limite): array
    {
        // El límite es un entero que decide el servicio (nunca entrada del usuario).
        $sentencia = Database::conexion()->prepare(
            'SELECT TOP ' . max(1, $limite) . ' ' . self::COLUMNAS . ' ' . self::ORIGEN
            . ' WHERE p.idSucursal = :sucursal ORDER BY p.fechaHoraPago DESC, p.idPago DESC',
        );
        $sentencia->bindValue(':sucursal', $idSucursal, PDO::PARAM_INT);
        $sentencia->execute();

        return array_map([self::class, 'aPago'], $sentencia->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Total por método y total general en una sola consulta (GROUP BY ROLLUP). El total general llega con la clave «total». */
    public function totalesDeSucursal(int $idSucursal): array
    {
        $sentencia = Database::conexion()->prepare(
            "SELECT metodoPago, SUM(monto) AS total, GROUPING(metodoPago) AS esTotal FROM Pago
             WHERE idSucursal = :sucursal AND estadoPago = 'REGISTRADO'
             GROUP BY ROLLUP (metodoPago)",
        );
        $sentencia->bindValue(':sucursal', $idSucursal, PDO::PARAM_INT);
        $sentencia->execute();

        $totales = ['total' => 0];
        foreach ($sentencia->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $clave = (int) $fila['esTotal'] === 1 ? 'total' : (string) $fila['metodoPago'];
            $totales[$clave] = self::aCentimos((string) $fila['total']);
        }

        return $totales;
    }

    public function listarDePersona(int $idPersona, int $limite): array
    {
        $sentencia = Database::conexion()->prepare(
            'SELECT TOP ' . max(1, $limite) . ' ' . self::COLUMNAS . ' ' . self::ORIGEN . ' ' . self::DE_PERSONA
            . ' ORDER BY p.fechaHoraPago DESC, p.idPago DESC',
        );
        $sentencia->bindValue(':remitente', $idPersona, PDO::PARAM_INT);
        $sentencia->bindValue(':destinatario', $idPersona, PDO::PARAM_INT);
        $sentencia->execute();

        return array_map([self::class, 'aPago'], $sentencia->fetchAll(PDO::FETCH_ASSOC));
    }

    public function totalPagadoDePersona(int $idPersona): int
    {
        $sentencia = Database::conexion()->prepare(
            "SELECT COALESCE(SUM(p.monto), 0) FROM Pago AS p
             INNER JOIN Envio AS e ON e.idEnvio = p.idEnvio
             INNER JOIN Reserva AS r ON r.idReserva = e.idReserva
             WHERE p.estadoPago = 'REGISTRADO'
               AND ((p.pagadoPor = 'REMITENTE' AND r.idPersonaRemitente = :remitente)
                 OR (p.pagadoPor = 'DESTINATARIO' AND r.idPersonaDestinatario = :destinatario))",
        );
        $sentencia->bindValue(':remitente', $idPersona, PDO::PARAM_INT);
        $sentencia->bindValue(':destinatario', $idPersona, PDO::PARAM_INT);
        $sentencia->execute();
        $total = $sentencia->fetchColumn();
        $sentencia->closeCursor();

        return self::aCentimos((string) $total);
    }

    /** Errores de negocio de los procedimientos de pagos (THROW 50xxx) al contrato JSON de siempre. Otros errores pasan tal cual. */
    public static function traducir(PDOException $excepcion): Throwable
    {
        $mensaje = (string) ($excepcion->errorInfo[2] ?? '');

        return match ((int) ($excepcion->errorInfo[1] ?? 0)) {
            50102 => new HttpException(409, 'envio_anulado', 'El envío está anulado: no admite pagos.'),
            50103 => new HttpException(409, 'envio_entregado', 'El envío ya fue entregado: no admite más pagos.'),
            50104 => new HttpException(409, 'envio_devuelto', 'El envío fue devuelto: no admite pagos.'),
            50105 => new HttpException(409, 'envio_pagado', 'El envío ya está pagado por completo.'),
            50106 => new HttpException(422, 'datos_invalidos', 'Revisa los datos del pago.', [], [
                'monto' => sprintf('El monto supera el saldo del envío (S/ %s).', Tarifas::formatoSoles(
                    preg_match('/saldo=(\d+(?:\.\d+)?)/', $mensaje, $m) === 1 ? self::aCentimos($m[1]) : 0,
                )),
            ]),
            50203 => new HttpException(409, 'envio_entregado', 'El envío ya fue entregado: sus pagos ya no se anulan. Los reembolsos no se gestionan en este sistema.'),
            50204 => new HttpException(409, 'envio_devuelto', 'El envío fue devuelto: sus pagos ya no se anulan. Los reembolsos no se gestionan en este sistema.'),
            default => $excepcion,
        };
    }


    /** @param array<string, mixed> $fila */
    private static function aPago(array $fila): array
    {
        return [
            'idPago' => (int) $fila['idPago'],
            'fechaHoraPago' => substr((string) $fila['fechaHoraPago'], 0, 19),
            'monto' => (string) $fila['monto'],
            'metodoPago' => (string) $fila['metodoPago'],
            'pagadoPor' => (string) $fila['pagadoPor'],
            'estadoPago' => (string) $fila['estadoPago'],
            'codigoSeguimiento' => (string) $fila['codigoSeguimiento'],
            'idSucursal' => (int) $fila['idSucursal'],
            'sucursalCodigo' => (string) $fila['sucursalCodigo'],
            'sucursalNombre' => (string) $fila['sucursalNombre'],
            'saldoPendiente' => (int) ($fila['saldoPendiente'] ?? 0) === 1,
        ];
    }

    private static function aCentimos(string $decimal): int
    {
        return (int) round(((float) $decimal) * 100);
    }
}
