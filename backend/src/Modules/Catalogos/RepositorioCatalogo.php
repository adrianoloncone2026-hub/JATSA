<?php
declare(strict_types=1);

namespace Jatsa\Modules\Catalogos;

/** Acceso a Sucursal, Telefono_Sucursal, Ruta y Vehiculo para los catálogos del GERENTE (módulo 10). */
interface RepositorioCatalogo
{

    /** @return list<array<string, mixed>> codigoSucursal, nombre, departamento, provincia, distrito, direccion, activa (bool), telefonos list<string>. */
    public function sucursales(): array;

    /**
     * Crea la sucursal con sus teléfonos en una transacción. Lanza HttpException 409 si el código ya existe.
     * @param array<string, string> $datos codigoSucursal, nombre, departamento, provincia, distrito, direccion
     * @param list<string>          $telefonos
     */
    public function crearSucursal(array $datos, array $telefonos): void;

    /**
     * Actualiza los datos (no el código) y reemplaza los teléfonos, en una transacción. false si la sucursal no existe.
     * @param array<string, string> $datos nombre, departamento, provincia, distrito, direccion
     * @param list<string>          $telefonos
     */
    public function actualizarSucursal(string $codigo, array $datos, array $telefonos): bool;

    /**
     * Cambia `activa`. Bloquea la sucursal y llama a $decidir con ['activa' => bool, 'personalActivo' => int,
     * @param callable(array<string, mixed>): void $decidir
     */
    public function cambiarEstadoSucursal(string $codigo, bool $activa, callable $decidir): ?bool;


    /**
     * @return list<array<string, mixed>> idRuta, origenCodigo, origenNombre, destinoCodigo, destinoNombre, tipoEnvio, precioBase,
     * precioPorKm, distanciaKm, tiempoHoras, vigenteDesde (AAAA-MM-DD), vigenteHasta (?AAAA-MM-DD)
     */
    public function rutas(): array;

    /**
     * Inserta una ruta nueva con vigenteDesde = $hoy. En UNA transacción bloquea las dos sucursales (por id ascendente, UPDLOCK, HOLDLOCK)
     * @param array{tipoEnvio: string, precioBase: string, precioPorKm: string, distanciaKm: string, tiempoHoras: int} $datos
     * @param callable(array<string, mixed>): void $decidir
     * @return array<string, mixed>
     */
    public function crearRuta(string $codigoOrigen, string $codigoDestino, array $datos, string $hoy, callable $decidir): array;
    /**
     * «Nuevo precio»: llama a usp_Ruta_NuevoPrecio, que es dueño de la transacción (cierra la vigencia anterior y registra la nueva) y aplica
     * las reglas de tarifa cerrada o vigente desde hoy (409). Devuelve la fila nueva, o null si la tarifa no existe.
     * @param array{precioBase: string, precioPorKm: string, distanciaKm: string, tiempoHoras: int} $datos
     * @return array<string, mixed>|null
     */
    public function nuevoPrecio(int $idRuta, array $datos, string $hoy): ?array;


    /** @return list<array<string, mixed>> placa, tipoVehiculo, capacidadKg, activo (bool), viajesAbiertos (int) */
    public function vehiculos(): array;

    public function crearVehiculo(string $placa, string $tipoVehiculo, string $capacidadKg): void;

    /**
     * Cambia tipo y capacidad. Bloquea el vehículo y llama a $decidir con ['cargaMaximaKg' => string] (el mayor peso cargado en
     * @param callable(array<string, mixed>): void $decidir
     */
    public function actualizarVehiculo(string $placa, string $tipoVehiculo, string $capacidadKg, callable $decidir): ?bool;

    /**
     * Cambia `activo`. Bloquea el vehículo y llama a $decidir con ['activo' => bool, 'viajesAbiertos' => int]. null si no existe.
     * @param callable(array<string, mixed>): void $decidir
     */
    public function cambiarEstadoVehiculo(string $placa, bool $activo, callable $decidir): ?bool;
}
