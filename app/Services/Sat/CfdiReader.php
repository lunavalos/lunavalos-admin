<?php

namespace App\Services\Sat;

/**
 * Lee lo que importa de un CFDI 3.3 / 4.0 timbrado. Sin validar el sello: el
 * XML viene del SAT o de quien lo recibió, y aquí solo se necesita qué dice.
 */
final class CfdiReader
{
    /** @return array<string, mixed> */
    public static function read(string $xml): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadXML(ltrim($xml, "\xEF\xBB\xBF \t\r\n"), LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if (! $ok || $dom->documentElement?->localName !== 'Comprobante') {
            throw new InvalidCfdi('El archivo no es un CFDI (falta el nodo Comprobante).');
        }

        $xpath = new \DOMXPath($dom);
        $one = fn (string $q) => $xpath->query($q)->item(0);
        $c = $dom->documentElement;
        $attr = fn (?\DOMNode $n, string $a) => $n instanceof \DOMElement && $n->hasAttribute($a) ? trim($n->getAttribute($a)) : null;

        $tfd = $one('//*[local-name()="TimbreFiscalDigital"]');
        $uuid = $attr($tfd, 'UUID');
        if (! $uuid) {
            throw new InvalidCfdi('El CFDI no está timbrado (no trae el UUID del timbre fiscal).');
        }
        $issuer = $one('/*/*[local-name()="Emisor"]');
        $receiver = $one('/*/*[local-name()="Receptor"]');
        $taxes = $one('/*/*[local-name()="Impuestos"]');
        $concept = $one('/*/*[local-name()="Conceptos"]/*[local-name()="Concepto"]');
        $num = fn (?string $v) => round((float) ($v ?? 0), 2);

        return [
            'uuid'           => strtoupper($uuid),
            'cfdi_type'      => strtoupper((string) $attr($c, 'TipoDeComprobante')),
            'series'         => $attr($c, 'Serie'),
            'folio'          => $attr($c, 'Folio'),
            'issued_at'      => (string) $attr($c, 'Fecha'),
            'issuer_rfc'     => strtoupper((string) $attr($issuer, 'Rfc')),
            'issuer_name'    => $attr($issuer, 'Nombre'),
            'issuer_regime'  => $attr($issuer, 'RegimenFiscal'),
            'receiver_rfc'   => strtoupper((string) $attr($receiver, 'Rfc')),
            'cfdi_use'       => $attr($receiver, 'UsoCFDI'),
            'payment_method' => $attr($c, 'MetodoPago'),
            'payment_form'   => $attr($c, 'FormaPago'),
            'currency'       => $attr($c, 'Moneda') ?: 'MXN',
            'exchange_rate'  => (float) ($attr($c, 'TipoCambio') ?: 1),
            'subtotal'       => $num($attr($c, 'SubTotal')),
            'discount'       => $num($attr($c, 'Descuento')),
            'taxes'          => $num($attr($taxes, 'TotalImpuestosTrasladados')),
            'retentions'     => $num($attr($taxes, 'TotalImpuestosRetenidos')),
            'total'          => $num($attr($c, 'Total')),
            'concept'        => ($d = $attr($concept, 'Descripcion')) ? mb_substr($d, 0, 250) : null,
        ];
    }
}
