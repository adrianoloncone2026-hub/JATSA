<?php
declare(strict_types=1);

namespace Jatsa\Modules\Pagos;

use Jatsa\Modules\Reservas\RepositorioReservas;
use Jatsa\Modules\Reservas\ReservaRepository;
use Jatsa\Modules\Reservas\VentanillaService;
use Jatsa\Shared\HttpException;
use Jatsa\Shared\Tarifas;

/** Pagos y Caja. */
final class PagoService
{
    public const METODOS = ['EFECTIVO', 'TARJETA', 'BILLETERA', 'TRANSFERENCIA'];
    public const PAGADO_POR = ['REMITENTE', 'DESTINATARIO'];

    public const MAX_LISTA = 200;

    private readonly RepositorioPagos $pagos;
    private readonly RepositorioReservas $reservas;

    public function __construct(?RepositorioPagos $pagos = null, ?RepositorioReservas $reservas = null)
    {
        $this->pagos = $pagos ?? new PagoRepository();
        $this->reservas = $reservas ?? new ReservaRepository();
    }


    /**
     * @param array<string, mixed> $usuario
     * @return array<string, mixed>
     */
    public function envioParaCobro(array $usuario, string $codigoSeguimiento): array
    {
        $sucursal = VentanillaService::sucursalDe($usuario);
        $codigo = strtoupper(trim($codigoSeguimiento));
        $envio = preg_match('/^EN[A-Z0-9]{10}$/', $codigo) === 1 ? $this->pagos->buscarEnvioParaCobro($codigo) : null;

        if ($envio === null || !self::esDeLaSucursal($envio, $sucursal['id'])) {
            throw self::envioNoEncontrado();
        }

        return self::presentarEnvio($envio, $sucursal['id']);
    }

    /**
     * @param array<string, mixed> $usuario
     * @param array<string, mixed> $datos codigoSeguimiento, monto, pagadoPor, metodoPago
     * @return array{pago: array<string, mixed>, envio: array<string, mixed>}
     */
    public function registrar(array $usuario, array $datos): array
    {
        $sucursal = VentanillaService::sucursalDe($usuario);

        $errores = [];
        $codigo = strtoupper(self::texto($datos, 'codigoSeguimiento'));
        if (preg_match('/^EN[A-Z0-9]{10}$/', $codigo) !== 1) {
            $errores['codigoSeguimiento'] = 'El código de seguimiento empieza con EN y tiene 12 caracteres.';
        }

        $centimos = self::montoEnCentimos($datos['monto'] ?? null);
        if ($centimos === null) {
            $errores['monto'] = 'Ingresa el monto en soles, con hasta 2 decimales.';
        } elseif ($centimos <= 0) {
            $errores['monto'] = 'El monto debe ser mayor que 0.';
        }

        $pagadoPor = strtoupper(self::texto($datos, 'pagadoPor'));
        if (!in_array($pagadoPor, self::PAGADO_POR, true)) {
            $errores['pagadoPor'] = 'Elige REMITENTE o DESTINATARIO.';
        }

        $metodo = strtoupper(self::texto($datos, 'metodoPago'));
        if (!in_array($metodo, self::METODOS, true)) {
            $errores['metodoPago'] = 'Elige EFECTIVO, TARJETA, BILLETERA o TRANSFERENCIA.';
        }

        if ($errores !== []) {
            throw new HttpException(422, 'datos_invalidos', 'Revisa los datos del pago.', [], $errores);
        }

        // Las reglas del cobro (envío de la sucursal, estado, saldo) se aplican en usp_Pago_Registrar, con el envío bloqueado.
        $idPago = $this->pagos->registrar($codigo, $sucursal['id'], Tarifas::formatoSoles((int) $centimos), $metodo, $pagadoPor);
        if ($idPago === null) {
            throw self::envioNoEncontrado();
        }

        $pago = $this->pagos->buscarPago($idPago) ?? throw new HttpException(404, 'pago_no_encontrado', 'No se encontró el pago.');
        $envio = $this->pagos->buscarEnvioParaCobro($codigo) ?? throw self::envioNoEncontrado();

        return ['pago' => self::presentarPago($pago), 'envio' => self::presentarEnvio($envio, $sucursal['id'])];
    }

    /**
     * @param array<string, mixed> $usuario
     * @return array<string, mixed>
     */
    public function anular(array $usuario, string $id): array
    {
        $sucursal = VentanillaService::sucursalDe($usuario);
        if (preg_match('/^[1-9]\d{0,8}$/', $id) !== 1) {
            throw self::pagoNoEncontrado();
        }

        // Las reglas (pago de la sucursal, ya anulado, envío entregado o devuelto) se aplican en usp_Pago_Anular, con el envío bloqueado.
        $hecho = $this->pagos->anular((int) $id, $sucursal['id']);
        if ($hecho === null) {
            throw self::pagoNoEncontrado();
        }
        if ($hecho === false) {
            throw new HttpException(409, 'pago_anulado', 'El pago ya estaba anulado.');
        }

        $anulado = $this->pagos->buscarPago((int) $id) ?? throw self::pagoNoEncontrado();

        return self::presentarPago($anulado);
    }

    /**
     * @param array<string, mixed> $usuario
     * @return array<string, mixed>
     */
    public function cobradosEnLaSucursal(array $usuario): array
    {
        $sucursal = VentanillaService::sucursalDe($usuario);
        $filas = $this->pagos->listarDeSucursal($sucursal['id'], self::MAX_LISTA + 1);
        $hayMas = count($filas) > self::MAX_LISTA;
        $porMetodo = $this->pagos->totalesDeSucursal($sucursal['id']);

        $totales = [];
        foreach (self::METODOS as $metodo) {
            $totales[$metodo] = Tarifas::formatoSoles($porMetodo[$metodo] ?? 0);
        }
        $totales['total'] = Tarifas::formatoSoles($porMetodo['total'] ?? 0);   // total general: fila de ROLLUP

        return [
            'sucursal' => ['codigo' => $sucursal['codigo'], 'nombre' => $sucursal['nombre']],
            'pagos' => array_map([self::class, 'presentarPago'], array_slice($filas, 0, self::MAX_LISTA)),
            'hayMas' => $hayMas,
            'totales' => $totales,
        ];
    }


    /**
     * @param array<string, mixed> $usuario
     * @return array<string, mixed>
     */
    public function misPagos(array $usuario): array
    {
        $idPersona = $this->reservas->idPersonaDeUsuario((int) ($usuario['id'] ?? 0));
        if ($idPersona === null) {
            throw new HttpException(404, 'cuenta_no_encontrada', 'No se encontró la cuenta.');
        }

        $filas = $this->pagos->listarDePersona($idPersona, self::MAX_LISTA + 1);

        return [
            'pagos' => array_map([self::class, 'presentarPago'], array_slice($filas, 0, self::MAX_LISTA)),
            'hayMas' => count($filas) > self::MAX_LISTA,
            'totalPagado' => Tarifas::formatoSoles($this->pagos->totalPagadoDePersona($idPersona)),
        ];
    }


    /** @param array<string, mixed> $envio */
    private static function esDeLaSucursal(array $envio, int $idSucursal): bool
    {
        return in_array($idSucursal, [$envio['idSucursalOrigen'], $envio['idSucursalDestino']], true);
    }

    private static function pagoNoEncontrado(): HttpException
    {
        return new HttpException(404, 'pago_no_encontrado', 'No se encontró el pago en esta caja.');
    }

    private static function envioNoEncontrado(): HttpException
    {
        return new HttpException(404, 'envio_no_encontrado', 'No se encontró el envío.');
    }

    private static function montoEnCentimos(mixed $monto): ?int
    {
        if (is_int($monto) || is_float($monto)) {
            $monto = (string) $monto;
        }
        if (!is_string($monto)) {
            return null;
        }
        $monto = str_replace(',', '.', trim($monto));
        if (preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/', $monto, $partes) !== 1) {
            return null;
        }

        return (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '', 2, '0');
    }

    /**
     * @param array<string, mixed> $envio
     * @return array<string, mixed>
     */
    private static function presentarEnvio(array $envio, int $idSucursal): array
    {
        $importe = self::aCentimos($envio['importe']);
        $pagado = self::aCentimos($envio['pagado']);
        $enDestino = $idSucursal === $envio['idSucursalDestino'] && $idSucursal !== $envio['idSucursalOrigen'];

        return [
            'codigoSeguimiento' => $envio['codigoSeguimiento'],
            'estado' => $envio['estado'],
            'origen' => $envio['origen'],
            'destino' => $envio['destino'],
            'remitente' => $envio['remitente'],
            'destinatario' => $envio['destinatario'],
            'importe' => Tarifas::formatoSoles($importe),
            'pagado' => Tarifas::formatoSoles($pagado),
            'saldo' => Tarifas::formatoSoles(max(0, $importe - $pagado)),
            'pagadoPorSugerido' => $enDestino ? 'DESTINATARIO' : 'REMITENTE',
            'pagos' => array_map([self::class, 'presentarPago'], $envio['pagos']),
        ];
    }

    /**
     * @param array<string, mixed> $pago
     * @return array<string, mixed>
     */
    private static function presentarPago(array $pago): array
    {
        return [
            'id' => $pago['idPago'],
            'fechaHora' => $pago['fechaHoraPago'],
            'codigoSeguimiento' => $pago['codigoSeguimiento'],
            'monto' => Tarifas::formatoSoles(self::aCentimos($pago['monto'])),
            'metodoPago' => $pago['metodoPago'],
            'pagadoPor' => $pago['pagadoPor'],
            'estado' => $pago['estadoPago'],
            'sucursal' => ['codigo' => $pago['sucursalCodigo'], 'nombre' => $pago['sucursalNombre']],
            'saldoPendiente' => (bool) ($pago['saldoPendiente'] ?? false),
        ];
    }

    private static function aCentimos(string $decimal): int
    {
        return (int) round(((float) $decimal) * 100);
    }

    /** @param array<string, mixed> $datos */
    private static function texto(array $datos, string $clave): string
    {
        $valor = $datos[$clave] ?? '';

        return is_string($valor) ? trim($valor) : '';
    }
}
