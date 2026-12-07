/*
  JATSA - Unidad 2: vistas, función, procedimientos almacenados y disparador.
  Script APARTE: no modifica docs/JATSA_Envios-SQLQuery1 (1).sql ni crea/altera tablas ni datos.
  Se ejecuta DESPUÉS del script original, con la base de JATSA seleccionada. Es idempotente (CREATE OR ALTER,
  SQL Server 2016 SP1 o superior). El backend lo necesita: sin estos objetos fallan pagos, entregas, viajes,
  rastreo, historial, despacho, reservas, tarifas, resumen y exportaciones.
  Para revertir: unidad2_revertir.sql (y volver a la versión anterior de los repositorios PHP).

  PROPIETARIO DE LA TRANSACCIÓN (regla única):
    - usp_Pago_Registrar, usp_Pago_Anular, usp_Ruta_NuevoPrecio y usp_Viaje_Marcar*: el PROCEDIMIENTO es dueño de
      BEGIN / COMMIT / ROLLBACK. PHP los llama SIN transacción abierta.
    - usp_Envio_ObtenerSaldo, usp_Reserva_VencerPendientes y los de lectura: no abren transacción; si PHP ya tiene
      una abierta (Entregas), el dueño es PHP.
  Errores de negocio: THROW 50xxx (el backend los traduce al contrato JSON existente):
    50101 envío no encontrado o de otra sucursal   50102 envío anulado     50103 envío entregado
    50104 envío devuelto   50105 envío ya pagado   50106 monto supera el saldo (mensaje 'saldo=NN.NN')
    50201 pago no encontrado o de otra sucursal    50202 pago ya anulado   50203 envío entregado   50204 envío devuelto
    50301 tarifa no encontrada   50302 tarifa cerrada   50303 tarifa vigente desde hoy
*/
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* VISTA: una fila por envío con sus totales. El importe sale de Bulto y lo pagado solo de pagos REGISTRADO.
   Usada por Pagos, Entregas, Envios (historial), Publico (rastreo), Despacho, Viajes y Reportes.
   Bulto y Pago se agrupan POR SEPARADO (GROUP BY idEnvio) antes de unirse a Envio: así un JOIN 1:N nunca repite importes. */
CREATE OR ALTER VIEW dbo.vw_EnvioTotales
AS
SELECT e.idEnvio,
       e.codigoSeguimiento,
       e.estadoEnvio,
       COALESCE(b.cantidadBultos, 0) AS cantidadBultos,
       COALESCE(b.pesoKg, 0) AS pesoKg,
       COALESCE(b.importe, 0) AS importe,
       COALESCE(p.pagado, 0) AS pagado
FROM dbo.Envio AS e
LEFT JOIN (SELECT idEnvio, COUNT(*) AS cantidadBultos, SUM(pesoKg) AS pesoKg, SUM(costo) AS importe
           FROM dbo.Bulto GROUP BY idEnvio) AS b ON b.idEnvio = e.idEnvio
LEFT JOIN (SELECT idEnvio, SUM(monto) AS pagado
           FROM dbo.Pago WHERE estadoPago = 'REGISTRADO' GROUP BY idEnvio) AS p ON p.idEnvio = e.idEnvio;
GO

/* VISTA: una fila por viaje con la cantidad de envíos, el peso cargado y la capacidad de su vehículo.
   Parte de vw_EnvioTotales (una fila por envío), así que unir Envio_Viaje no multiplica pesos. Un viaje sin carga da 0 y 0. */
CREATE OR ALTER VIEW dbo.vw_ViajeResumen
AS
SELECT v.idViaje,
       v.idVehiculo,
       ve.capacidadKg,
       COUNT(ev.idEnvio) AS cantidadEnvios,
       COALESCE(SUM(t.pesoKg), 0) AS pesoKg
FROM dbo.Viaje AS v
INNER JOIN dbo.Vehiculo AS ve ON ve.idVehiculo = v.idVehiculo
LEFT JOIN dbo.Envio_Viaje AS ev ON ev.idViaje = v.idViaje
LEFT JOIN dbo.vw_EnvioTotales AS t ON t.idEnvio = ev.idEnvio
GROUP BY v.idViaje, v.idVehiculo, ve.capacidadKg;
GO

/* FUNCIÓN EN LÍNEA: ids de viajes que cumplen los filtros opcionales de «Viajes y flota» (NULL = sin filtro).
   Cada filtro es un EXISTS: nunca multiplica filas, así que un viaje cuenta una vez. */
CREATE OR ALTER FUNCTION dbo.fn_ViajesFiltrados
(
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
)
RETURNS TABLE
AS
RETURN
(
    SELECT v.idViaje
    FROM dbo.Viaje AS v
    WHERE (@codigoSucursal IS NULL OR EXISTS (SELECT 1 FROM dbo.Sucursal AS s
              WHERE s.codigoSucursal = @codigoSucursal AND s.idSucursal IN (v.idSucursalOrigen, v.idSucursalDestino)))
      AND (@placa IS NULL OR EXISTS (SELECT 1 FROM dbo.Vehiculo AS fv WHERE fv.idVehiculo = v.idVehiculo AND fv.placa = @placa))
      AND (@nombreTransportista IS NULL OR EXISTS (SELECT 1 FROM dbo.Usuario AS ft
              WHERE ft.idUsuario = v.idUsuarioTransportista AND ft.nombreUsuario = @nombreTransportista))
      AND (@tipoEnvio IS NULL OR EXISTS (SELECT 1 FROM dbo.Envio_Viaje AS fe
              INNER JOIN dbo.Bulto AS fb ON fb.idEnvio = fe.idEnvio
              INNER JOIN dbo.Ruta AS fr ON fr.idRuta = fb.idRuta
              WHERE fe.idViaje = v.idViaje AND fr.tipoEnvio = @tipoEnvio))
);
GO

/* PROCEDIMIENTO (OUTPUT): importe, pagado y saldo de un envío. No abre transacción: lee con lo que el llamador ya haya bloqueado. */
CREATE OR ALTER PROCEDURE dbo.usp_Envio_ObtenerSaldo
    @idEnvio INT,
    @importe DECIMAL(12, 2) OUTPUT,
    @pagado DECIMAL(12, 2) OUTPUT,
    @saldo DECIMAL(12, 2) OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    SELECT @importe = importe, @pagado = pagado FROM dbo.vw_EnvioTotales WHERE idEnvio = @idEnvio;
    SET @saldo = @importe - @pagado;
END;
GO

/* PROCEDIMIENTO TRANSACCIONAL: registrar un pago (Caja). Dueño de la transacción: este procedimiento.
   1) bloquea el envío (UPDLOCK, HOLDLOCK) y comprueba que sea de la sucursal  2) estado  3) saldo (usp_Envio_ObtenerSaldo)
   4) monto <= saldo  5) INSERT  6) COMMIT. Cualquier error: ROLLBACK + THROW (no queda nada a medias). */
CREATE OR ALTER PROCEDURE dbo.usp_Pago_Registrar
    @codigoSeguimiento CHAR(12),
    @idSucursal INT,
    @monto DECIMAL(10, 2),
    @metodoPago VARCHAR(13),
    @pagadoPor VARCHAR(12) = 'REMITENTE',
    @idPago INT OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @idEnvio INT, @estado VARCHAR(11), @importe DECIMAL(12, 2), @pagado DECIMAL(12, 2), @saldo DECIMAL(12, 2), @mensaje NVARCHAR(100);

    BEGIN TRY
        BEGIN TRANSACTION;

        SELECT @idEnvio = e.idEnvio, @estado = e.estadoEnvio
        FROM dbo.Envio AS e WITH (UPDLOCK, HOLDLOCK)
        INNER JOIN dbo.Reserva AS r ON r.idReserva = e.idReserva
        WHERE e.codigoSeguimiento = @codigoSeguimiento AND @idSucursal IN (r.idSucursalOrigen, r.idSucursalDestino);

        IF @idEnvio IS NULL THROW 50101, N'Envío no encontrado.', 1;
        IF @estado = 'ANULADO' THROW 50102, N'El envío está anulado.', 1;
        IF @estado = 'ENTREGADO' THROW 50103, N'El envío ya fue entregado.', 1;
        IF @estado = 'DEVUELTO' THROW 50104, N'El envío fue devuelto.', 1;

        EXEC dbo.usp_Envio_ObtenerSaldo @idEnvio, @importe OUTPUT, @pagado OUTPUT, @saldo OUTPUT;

        IF @saldo <= 0 THROW 50105, N'El envío ya está pagado por completo.', 1;
        IF @monto > @saldo
        BEGIN
            SET @mensaje = CONCAT(N'saldo=', CAST(@saldo AS VARCHAR(15)));
            THROW 50106, @mensaje, 1;
        END;

        INSERT INTO dbo.Pago (idEnvio, idSucursal, monto, metodoPago, pagadoPor)
        VALUES (@idEnvio, @idSucursal, @monto, @metodoPago, @pagadoPor);
        SET @idPago = SCOPE_IDENTITY();

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        THROW;
    END CATCH;
END;
GO

/* PROCEDIMIENTO TRANSACCIONAL: anular un pago (nunca se borra). Dueño de la transacción: este procedimiento.
   Bloquea primero el envío (mismo orden que registrar y la entrega: quedan serializados). */
CREATE OR ALTER PROCEDURE dbo.usp_Pago_Anular
    @idPago INT,
    @idSucursal INT
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @idEnvio INT, @estadoEnvio VARCHAR(11), @sucursalPago INT, @estadoPago VARCHAR(10);

    BEGIN TRY
        BEGIN TRANSACTION;

        SELECT @idEnvio = idEnvio FROM dbo.Pago WHERE idPago = @idPago;   -- Pago.idEnvio no cambia nunca
        IF @idEnvio IS NULL THROW 50201, N'Pago no encontrado.', 1;

        SELECT @estadoEnvio = estadoEnvio FROM dbo.Envio WITH (UPDLOCK, HOLDLOCK) WHERE idEnvio = @idEnvio;
        SELECT @sucursalPago = idSucursal, @estadoPago = estadoPago FROM dbo.Pago WHERE idPago = @idPago;

        IF @sucursalPago <> @idSucursal THROW 50201, N'Pago no encontrado.', 1;
        IF @estadoPago = 'ANULADO' THROW 50202, N'El pago ya estaba anulado.', 1;
        IF @estadoEnvio = 'ENTREGADO' THROW 50203, N'El envío ya fue entregado.', 1;
        IF @estadoEnvio = 'DEVUELTO' THROW 50204, N'El envío fue devuelto.', 1;

        UPDATE dbo.Pago SET estadoPago = 'ANULADO'
        WHERE idPago = @idPago AND idSucursal = @idSucursal AND estadoPago = 'REGISTRADO';
        IF @@ROWCOUNT <> 1 THROW 50202, N'El pago ya estaba anulado.', 1;

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        THROW;
    END CATCH;
END;
GO

/* PROCEDIMIENTO (parámetros con DEFAULT y OUTPUT): vence las reservas PENDIENTES que cumplieron el plazo.
   @horas = plazo (el backend pasa su constante); @referencia NULL = reloj de SQL Server. Una sola sentencia: atómica sin transacción. */
CREATE OR ALTER PROCEDURE dbo.usp_Reserva_VencerPendientes
    @horas INT = 72,
    @referencia DATETIME2(0) = NULL,
    @vencidas INT = 0 OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE dbo.Reserva SET estadoReserva = 'VENCIDA'
    WHERE estadoReserva = 'PENDIENTE'
      AND fechaHoraReserva <= DATEADD(HOUR, -@horas, COALESCE(@referencia, SYSDATETIME()));
    SET @vencidas = @@ROWCOUNT;
END;
GO

/* PROCEDIMIENTO TRANSACCIONAL: nuevo precio de una tarifa. Cierra la vigencia anterior (vigenteHasta = ayer) y registra la nueva fila
   (vigente desde hoy). Dueño de la transacción: este procedimiento. Si algo falla, la tarifa anterior queda intacta (ROLLBACK). */
CREATE OR ALTER PROCEDURE dbo.usp_Ruta_NuevoPrecio
    @idRuta INT,
    @precioBase DECIMAL(8, 2),
    @precioPorKm DECIMAL(6, 3),
    @distanciaKm DECIMAL(7, 1),
    @tiempoHoras SMALLINT,
    @hoy DATE = NULL,
    @idRutaNueva INT OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @origen INT, @destino INT, @tipo VARCHAR(7), @desde DATE, @hasta DATE;
    SET @hoy = COALESCE(@hoy, CAST(SYSDATETIME() AS DATE));

    BEGIN TRY
        BEGIN TRANSACTION;

        SELECT @origen = idSucursalOrigen, @destino = idSucursalDestino, @tipo = tipoEnvio, @desde = vigenteDesde, @hasta = vigenteHasta
        FROM dbo.Ruta WITH (UPDLOCK, HOLDLOCK) WHERE idRuta = @idRuta;

        IF @origen IS NULL THROW 50301, N'Tarifa no encontrada.', 1;
        IF @hasta IS NOT NULL THROW 50302, N'Esa tarifa ya no está vigente.', 1;
        IF @desde >= @hoy THROW 50303, N'Esa tarifa entró en vigor hoy.', 1;

        UPDATE dbo.Ruta SET vigenteHasta = DATEADD(DAY, -1, @hoy) WHERE idRuta = @idRuta;

        INSERT INTO dbo.Ruta (idSucursalOrigen, idSucursalDestino, tipoEnvio, precioBase, precioPorKm, distanciaKm, tiempoHoras, vigenteDesde, vigenteHasta)
        VALUES (@origen, @destino, @tipo, @precioBase, @precioPorKm, @distanciaKm, @tiempoHoras, @hoy, NULL);
        SET @idRutaNueva = SCOPE_IDENTITY();

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        THROW;
    END CATCH;
END;
GO

/* PROCEDIMIENTO (opcional): envíos del período por estado, con los «antiguos» (en tránsito o en destino desde antes de @limiteAntiguedad).
   COUNT + SUM(CASE) + GROUP BY. @codigoSucursal NULL = toda la red. */
CREATE OR ALTER PROCEDURE dbo.usp_Resumen_EnviosPorEstado
    @desde DATETIME2(0),
    @hasta DATETIME2(0),
    @limiteAntiguedad DATETIME2(0),
    @codigoSucursal CHAR(6) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT e.estadoEnvio, COUNT(*) AS cantidad,
           SUM(CASE WHEN e.estadoEnvio IN ('EN_TRANSITO', 'EN_DESTINO') AND e.fechaHoraRegistro < @limiteAntiguedad THEN 1 ELSE 0 END) AS antiguos
    FROM dbo.Envio AS e
    INNER JOIN dbo.Reserva AS r ON r.idReserva = e.idReserva
    WHERE e.fechaHoraRegistro >= @desde AND e.fechaHoraRegistro < @hasta
      AND (@codigoSucursal IS NULL OR EXISTS (SELECT 1 FROM dbo.Sucursal AS s
            WHERE s.codigoSucursal = @codigoSucursal AND s.idSucursal IN (r.idSucursalOrigen, r.idSucursalDestino)))
    GROUP BY e.estadoEnvio;
END;
GO

/* PROCEDIMIENTO (opcional): total cobrado (pagos REGISTRADO) del período; los pagos de una sucursal son los cobrados en su caja. */
CREATE OR ALTER PROCEDURE dbo.usp_Resumen_Cobrado
    @desde DATETIME2(0),
    @hasta DATETIME2(0),
    @codigoSucursal CHAR(6) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT COALESCE(SUM(p.monto), 0) AS cobrado
    FROM dbo.Pago AS p
    WHERE p.estadoPago = 'REGISTRADO' AND p.fechaHoraPago >= @desde AND p.fechaHoraPago < @hasta
      AND (@codigoSucursal IS NULL OR EXISTS (SELECT 1 FROM dbo.Sucursal AS s
            WHERE s.idSucursal = p.idSucursal AND s.codigoSucursal = @codigoSucursal));
END;
GO

/* PROCEDIMIENTO (opcional): viajes en ruta y programados (sin llegada). Lo usan el Resumen (solo sucursal) y Viajes y flota (4 filtros). */
CREATE OR ALTER PROCEDURE dbo.usp_Viajes_Abiertos
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT COALESCE(SUM(CASE WHEN v.fechaHoraSalida IS NOT NULL THEN 1 ELSE 0 END), 0) AS enRuta,
           COALESCE(SUM(CASE WHEN v.fechaHoraSalida IS NULL THEN 1 ELSE 0 END), 0) AS programados
    FROM dbo.Viaje AS v
    WHERE v.fechaHoraLlegada IS NULL
      AND v.idViaje IN (SELECT idViaje FROM dbo.fn_ViajesFiltrados(@codigoSucursal, @placa, @nombreTransportista, @tipoEnvio));
END;
GO

/* PROCEDIMIENTO (opcional): viajes terminados en el período: COUNT, SUM del peso y AVG del uso de la capacidad (peso / capacidad). */
CREATE OR ALTER PROCEDURE dbo.usp_Flota_ViajesTerminados
    @desde DATETIME2(0),
    @hasta DATETIME2(0),
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT COUNT(*) AS viajes,
           COALESCE(SUM(r.pesoKg), 0) AS pesoKg,
           AVG(CASE WHEN r.capacidadKg > 0 THEN CAST(r.pesoKg AS FLOAT) / CAST(r.capacidadKg AS FLOAT) END) AS usoMedio
    FROM dbo.vw_ViajeResumen AS r
    INNER JOIN dbo.Viaje AS v ON v.idViaje = r.idViaje
    WHERE v.fechaHoraLlegada IS NOT NULL AND v.fechaHoraSalida >= @desde AND v.fechaHoraSalida < @hasta
      AND v.idViaje IN (SELECT idViaje FROM dbo.fn_ViajesFiltrados(@codigoSucursal, @placa, @nombreTransportista, @tipoEnvio));
END;
GO

/* PROCEDIMIENTO (opcional): envíos de los viajes terminados del período y cuántos pasaron por más de un viaje (transbordo).
   El conteo de viajes por envío usa GROUP BY ... HAVING COUNT(*) > 1 sobre TODOS los viajes del envío. */
CREATE OR ALTER PROCEDURE dbo.usp_Flota_Transbordos
    @desde DATETIME2(0),
    @hasta DATETIME2(0),
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    WITH enviosDelPeriodo AS (
        SELECT DISTINCT x.idEnvio
        FROM dbo.Envio_Viaje AS x
        INNER JOIN dbo.Viaje AS v ON v.idViaje = x.idViaje
        WHERE v.fechaHoraLlegada IS NOT NULL AND v.fechaHoraSalida >= @desde AND v.fechaHoraSalida < @hasta
          AND v.idViaje IN (SELECT idViaje FROM dbo.fn_ViajesFiltrados(@codigoSucursal, @placa, @nombreTransportista, @tipoEnvio))
    )
    SELECT (SELECT COUNT(*) FROM enviosDelPeriodo) AS envios,
           (SELECT COUNT(*) FROM (SELECT ev.idEnvio
                                  FROM dbo.Envio_Viaje AS ev
                                  INNER JOIN enviosDelPeriodo AS p ON p.idEnvio = ev.idEnvio
                                  GROUP BY ev.idEnvio
                                  HAVING COUNT(*) > 1) AS t) AS conTransbordo;
END;
GO

/* PROCEDIMIENTO (opcional): rendimiento de transportistas: viajes terminados y peso movido (COUNT, SUM, GROUP BY). */
CREATE OR ALTER PROCEDURE dbo.usp_Flota_Transportistas
    @desde DATETIME2(0),
    @hasta DATETIME2(0),
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT pe.nombreCompleto AS transportista, su.codigoSucursal AS sucursalCodigo,
           COUNT(*) AS viajes, COALESCE(SUM(r.pesoKg), 0) AS pesoKg
    FROM dbo.vw_ViajeResumen AS r
    INNER JOIN dbo.Viaje AS v ON v.idViaje = r.idViaje
    INNER JOIN dbo.Usuario AS u ON u.idUsuario = v.idUsuarioTransportista
    INNER JOIN dbo.Persona AS pe ON pe.idPersona = u.idPersona
    LEFT JOIN dbo.Sucursal AS su ON su.idSucursal = u.idSucursal
    WHERE v.fechaHoraLlegada IS NOT NULL AND v.fechaHoraSalida >= @desde AND v.fechaHoraSalida < @hasta
      AND v.idViaje IN (SELECT idViaje FROM dbo.fn_ViajesFiltrados(@codigoSucursal, @placa, @nombreTransportista, @tipoEnvio))
    GROUP BY v.idUsuarioTransportista, pe.nombreCompleto, su.codigoSucursal
    ORDER BY COUNT(*) DESC, pe.nombreCompleto;
END;
GO

/* PROCEDIMIENTO (opcional): viajes en ruta con su transportista y las horas de la ruta vigente en @hoy. */
CREATE OR ALTER PROCEDURE dbo.usp_Flota_ViajesEnRuta
    @hoy DATE,
    @codigoSucursal CHAR(6) = NULL,
    @placa VARCHAR(10) = NULL,
    @nombreTransportista NVARCHAR(60) = NULL,
    @tipoEnvio VARCHAR(7) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SELECT v.codigoViaje, so.codigoSucursal AS origenCodigo, so.nombre AS origenNombre,
           sd.codigoSucursal AS destinoCodigo, sd.nombre AS destinoNombre, ve.placa, pe.nombreCompleto AS transportista,
           CONVERT(VARCHAR(19), v.fechaHoraSalida, 120) AS salida,
           (SELECT MAX(r.tiempoHoras) FROM dbo.Ruta AS r
             WHERE r.idSucursalOrigen = v.idSucursalOrigen AND r.idSucursalDestino = v.idSucursalDestino
               AND r.vigenteDesde <= @hoy AND (r.vigenteHasta IS NULL OR r.vigenteHasta >= @hoy)) AS horas
    FROM dbo.Viaje AS v
    INNER JOIN dbo.Sucursal AS so ON so.idSucursal = v.idSucursalOrigen
    INNER JOIN dbo.Sucursal AS sd ON sd.idSucursal = v.idSucursalDestino
    INNER JOIN dbo.Vehiculo AS ve ON ve.idVehiculo = v.idVehiculo
    INNER JOIN dbo.Usuario AS u ON u.idUsuario = v.idUsuarioTransportista
    INNER JOIN dbo.Persona AS pe ON pe.idPersona = u.idPersona
    WHERE v.fechaHoraSalida IS NOT NULL AND v.fechaHoraLlegada IS NULL
      AND v.idViaje IN (SELECT idViaje FROM dbo.fn_ViajesFiltrados(@codigoSucursal, @placa, @nombreTransportista, @tipoEnvio))
    ORDER BY v.fechaHoraSalida, v.idViaje;
END;
GO

/* PROCEDIMIENTO: salida de un viaje. Marca Viaje y pasa su carga REGISTRADO -> EN_TRANSITO, todo o nada.
   Devuelve una fila: cambiado (1/0) y enviosActualizados. cambiado = 0 si el viaje no existe o ya salió.
   Quién puede hacerlo y si el vehículo o el transportista están ocupados lo decide el backend (ViajeService), que
   es el dueño de la transacción externa (bloquea vehículo y transportista); aquí BEGIN/COMMIT se anidan en la suya. */
CREATE OR ALTER PROCEDURE dbo.usp_Viaje_MarcarSalida
    @codigoViaje CHAR(12)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @idViaje INT, @cambiado INT = 0, @envios INT = 0;

    BEGIN TRY
        BEGIN TRANSACTION;

        SELECT @idViaje = idViaje FROM dbo.Viaje WITH (UPDLOCK, HOLDLOCK) WHERE codigoViaje = @codigoViaje;

        UPDATE dbo.Viaje SET fechaHoraSalida = SYSDATETIME() WHERE idViaje = @idViaje AND fechaHoraSalida IS NULL;
        SET @cambiado = @@ROWCOUNT;

        IF @cambiado = 1
        BEGIN
            UPDATE dbo.Envio SET estadoEnvio = 'EN_TRANSITO'
            WHERE estadoEnvio = 'REGISTRADO' AND idEnvio IN (SELECT idEnvio FROM dbo.Envio_Viaje WHERE idViaje = @idViaje);
            SET @envios = @@ROWCOUNT;
        END;

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        THROW;
    END CATCH;

    SELECT @cambiado AS cambiado, @envios AS enviosActualizados;
END;
GO

/* PROCEDIMIENTO: llegada de un viaje. Marca Viaje y pasa a EN_DESTINO solo la carga cuyo destino final es el del viaje
   (la que hace transbordo sigue EN_TRANSITO). cambiado = 0 si el viaje no existe, no salió, ya llegó o salió en este mismo segundo. */
CREATE OR ALTER PROCEDURE dbo.usp_Viaje_MarcarLlegada
    @codigoViaje CHAR(12)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @idViaje INT, @idDestino INT, @cambiado INT = 0, @envios INT = 0;

    BEGIN TRY
        BEGIN TRANSACTION;

        SELECT @idViaje = idViaje, @idDestino = idSucursalDestino
        FROM dbo.Viaje WITH (UPDLOCK, HOLDLOCK) WHERE codigoViaje = @codigoViaje;

        UPDATE dbo.Viaje SET fechaHoraLlegada = SYSDATETIME()
        WHERE idViaje = @idViaje AND fechaHoraSalida IS NOT NULL AND fechaHoraLlegada IS NULL
          AND fechaHoraSalida < CAST(SYSDATETIME() AS DATETIME2(0));
        SET @cambiado = @@ROWCOUNT;

        IF @cambiado = 1
        BEGIN
            UPDATE e SET e.estadoEnvio = 'EN_DESTINO'
            FROM dbo.Envio AS e
            INNER JOIN dbo.Envio_Viaje AS ev ON ev.idEnvio = e.idEnvio
            INNER JOIN dbo.Reserva AS r ON r.idReserva = e.idReserva
            WHERE ev.idViaje = @idViaje AND e.estadoEnvio = 'EN_TRANSITO' AND r.idSucursalDestino = @idDestino;
            SET @envios = @@ROWCOUNT;
        END;

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        THROW;
    END CATCH;

    SELECT @cambiado AS cambiado, @envios AS enviosActualizados;
END;
GO

/* DISPARADOR: un pago es un registro de caja. No se elimina y lo único que admite cambiar es REGISTRADO -> ANULADO.
   Protege frente a cambios hechos fuera del backend (SSMS u otros clientes); los CHECK no pueden comparar con el valor anterior.
   Trabaja por conjuntos (varias filas) y solo valida: no escribe nada, así que no hay recursividad ni efectos secundarios.
   Un solo registro inválido deshace toda la instrucción. */
CREATE OR ALTER TRIGGER dbo.trg_Pago_ProtegerRegistro
ON dbo.Pago
AFTER UPDATE, DELETE
AS
BEGIN
    SET NOCOUNT ON;

    IF NOT EXISTS (SELECT 1 FROM deleted) RETURN;

    IF NOT EXISTS (SELECT 1 FROM inserted)
        THROW 51001, N'Un pago no se elimina: debe anularse (estadoPago = ANULADO).', 1;

    IF EXISTS (
        SELECT 1
        FROM deleted AS d
        LEFT JOIN inserted AS i ON i.idPago = d.idPago
        WHERE i.idPago IS NULL
           OR i.idEnvio <> d.idEnvio
           OR i.idSucursal <> d.idSucursal
           OR i.fechaHoraPago <> d.fechaHoraPago
           OR i.monto <> d.monto
           OR i.metodoPago <> d.metodoPago
           OR i.pagadoPor <> d.pagadoPor
           OR (i.estadoPago <> d.estadoPago AND NOT (d.estadoPago = 'REGISTRADO' AND i.estadoPago = 'ANULADO'))
    )
        THROW 51002, N'Un pago registrado no se modifica: solo puede pasar de REGISTRADO a ANULADO.', 1;
END;
GO
