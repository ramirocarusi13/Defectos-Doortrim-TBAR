-- Estado de las piezas de ARMREST / ORNAMENTO que cargan los celulares (base EOL_TBAR).
-- eol_defectos tiene UNA FILA POR DEFECTO: una pieza con 3 defectos son 3 filas. Para
-- contar piezas hay que contar qr distintos, como aca.
--
--   PENDIENTE    se cargo el defecto, falta retrabajar
--   RETRABAJADO  el celular de retrabajo la dejo buena
--   SCRAP        el celular de retrabajo la descarto
--
-- marcado_at = cuando se cargo el defecto / reparado_at = cuando se definio.

-- 1) Una fila por pieza, desde hoy a las 06:00 (cambiar la fecha segun el turno)
DECLARE @desde datetime = DATEADD(hour, 6, CAST(CAST(GETDATE() AS date) AS datetime));

SELECT qr,
       CASE WHEN MAX(tipo) = 'ARM_REST' THEN 'ARMREST' ELSE 'ORNAMENTO' END AS pieza,
       MAX(modelo) AS modelo,
       COUNT(*)    AS defectos,
       CASE WHEN SUM(CASE WHEN estado = 'PENDIENTE' THEN 1 ELSE 0 END) > 0 THEN 'PENDIENTE'
            WHEN SUM(CASE WHEN estado = 'SCRAP'     THEN 1 ELSE 0 END) > 0 THEN 'SCRAP'
            ELSE 'RETRABAJADO' END AS estado,
       MIN(marcado_at)  AS cargado,
       MAX(reparado_at) AS definido
FROM dbo.eol_defectos WITH (NOLOCK)
WHERE flujo = 'DOOR' AND puesto_nombre = 'DOOR ESCANEO' AND marcado_at >= @desde
GROUP BY qr
ORDER BY cargado;

-- 2) Lo que se definio en cada hora (piezas)
SELECT CONVERT(char(10), reparado_at, 23) AS dia,
       DATEPART(hour, reparado_at)        AS hora,
       COUNT(DISTINCT CASE WHEN estado = 'SCRAP' THEN qr END)  AS scrap,
       COUNT(DISTINCT CASE WHEN estado <> 'SCRAP' THEN qr END) AS retrabajadas
FROM dbo.eol_defectos WITH (NOLOCK)
WHERE flujo = 'DOOR' AND puesto_nombre = 'DOOR ESCANEO'
  AND estado <> 'PENDIENTE' AND reparado_at >= @desde
GROUP BY CONVERT(char(10), reparado_at, 23), DATEPART(hour, reparado_at)
ORDER BY dia, hora;
