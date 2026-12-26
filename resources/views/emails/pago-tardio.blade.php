<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#022858;font-family:'Segoe UI',Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#022858;padding:32px 16px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,.15);">

  <tr><td style="background:{{ $recuperado ? '#1f7a4d' : '#b26a00' }};padding:28px 32px;text-align:center;">
    <h1 style="color:#ffffff;font-size:22px;margin:0 0 4px;">{{ $recuperado ? 'Pago tardío recuperado' : 'Pago tardío para revisar' }}</h1>
    <p style="color:rgba(255,255,255,.75);font-size:13px;margin:0;">{{ $registration?->evento_nombre }}</p>
  </td></tr>

  <tr><td style="padding:18px 32px;text-align:center;background:#f4f8fb;">
    <p style="color:#607080;font-size:11px;margin:0 0 2px;text-transform:uppercase;letter-spacing:1px;">Número de referencia</p>
    <p style="color:#1a2a3a;font-size:22px;font-weight:800;letter-spacing:4px;margin:0;">{{ $registration?->referencia }}</p>
  </td></tr>

  <tr><td style="padding:24px 32px;">
    <p style="font-size:14px;color:#1a2a3a;margin:0 0 12px;">
      Llegó un pago para esta inscripción cuando ya estaba cancelada por falta de pago, o quedó pagada sin corredor.
    </p>
    <table width="100%" cellpadding="6" cellspacing="0" style="font-size:13px;color:#1a2a3a;">
      <tr><td style="color:#607080;">Pasarela</td><td>{{ $registration?->tipo_pago }}</td></tr>
      <tr><td style="color:#607080;">Orden</td><td>{{ $caso->orden ?? '—' }}</td></tr>
      <tr><td style="color:#607080;">Monto de la inscripción</td><td>{{ $monto !== null ? 'Bs' . number_format((float) $monto, 2, '.', '') : '—' }}</td></tr>
      <tr><td style="color:#607080;">Estado actual</td><td>{{ $registration?->pago_status }}</td></tr>
    </table>
    <p style="font-size:14px;color:#1a2a3a;margin:16px 0 0;"><strong>Qué pasó:</strong> {{ $caso->detalle }}</p>
    @if ($recuperado)
      <p style="font-size:13px;color:#607080;margin:12px 0 0;">No hace falta hacer nada: el corredor quedó inscrito y recibe su comprobante.</p>
    @else
      <p style="font-size:13px;color:#607080;margin:12px 0 0;">Revisalo en el panel de administración con la referencia.</p>
    @endif
  </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
