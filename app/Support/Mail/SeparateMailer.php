<?php

namespace App\Support\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * Envía un correo a cada destinatario por separado (nadie ve a quién más se
 * mandó) y, al final, una sola copia interna.
 */
final class SeparateMailer
{
    /**
     * @param  array<int, string>  $recipients
     * @param  callable(): Mailable  $make  crea un correo nuevo para cada envío
     * @param  array<int, string>  $copyTo  quienes reciben la copia interna (uno solo correo)
     * @return array{sent: array<int, string>, failed: array<string, string>}
     */
    public static function send(array $recipients, callable $make, array $copyTo = []): array
    {
        $sent = [];
        $failed = [];
        $recipients = self::unique($recipients);

        foreach ($recipients as $email) {
            try {
                Mail::to($email)->send($make());
                $sent[] = $email;
            } catch (\Throwable $e) {
                report($e);
                $failed[$email] = $e->getMessage();
            }
        }

        // La copia interna va aparte, salvo a quien ya lo recibió como destinatario.
        $copyTo = array_values(array_diff(self::unique($copyTo), $recipients));
        if ($sent && $copyTo) {
            try {
                Mail::to($copyTo[0])->bcc(array_slice($copyTo, 1))->send($make());
            } catch (\Throwable $e) {
                report($e);
                $failed[$copyTo[0]] = $e->getMessage();
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** @return array<int, string> */
    private static function unique(array $emails): array
    {
        $out = [];
        foreach ($emails as $e) {
            $e = mb_strtolower(trim((string) $e));
            if ($e !== '' && ! in_array($e, $out, true)) {
                $out[] = $e;
            }
        }
        return $out;
    }
}
