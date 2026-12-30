<!DOCTYPE html>
<html>
<head><title>{{ $subjectLine }}</title></head>
<body style="font-family: Arial, sans-serif; color: #333; line-height: 1.6; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="text-align: center; margin-bottom: 20px;">
        <h2 style="color: #264ab3; margin: 0;">LUNAVALOS</h2>
    </div>

    {{-- El mensaje lo escribe quien envía; se muestra como texto, sin HTML. --}}
    <div>{!! nl2br(e($bodyText)) !!}</div>

    @if (count($files))
        <p style="margin-top: 20px; font-size: 13px; color: #666;">
            Adjuntos: {{ collect($files)->pluck('name')->implode(', ') }}
        </p>
    @endif

    <div style="margin-top: 40px; font-size: 12px; color: #999; text-align: center; border-top: 1px solid #eee; padding-top: 20px;">
        Enviado desde el sistema de administración de LunAvalos.
    </div>
</body>
</html>
