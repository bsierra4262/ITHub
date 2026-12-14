<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Unit;

use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Helpers\EmailList;
use ITHub\Api\Validators\ClienteValidator;
use PHPUnit\Framework\TestCase;

/**
 * Campos de mail con varios destinatarios separados por `;` o `,`.
 */
final class EmailListTest extends TestCase
{
    public function testParseSeparaPorPuntoYComaOComaYSacaRepetidos(): void
    {
        self::assertSame(
            ['a@x.com', 'b@y.com', 'c@z.com'],
            EmailList::parse(' a@x.com; b@y.com ,c@z.com;; A@X.com '),
        );
        self::assertSame([], EmailList::parse(null));
        self::assertSame([], EmailList::parse('  '));
    }

    public function testIsValidExigeQueTodasSeanEmails(): void
    {
        self::assertTrue(EmailList::isValid('a@x.com'));
        self::assertTrue(EmailList::isValid('a@x.com; b@y.com.ar'));
        self::assertFalse(EmailList::isValid('a@x.com; Victor: 11-3113-2111'));
        self::assertFalse(EmailList::isValid('a@x.com b@y.com'), 'separados por espacio no es una lista válida');
        self::assertFalse(EmailList::isValid(''));
        self::assertFalse(EmailList::isValid(null));
    }

    public function testNormalizeDejaLaFormaCanonica(): void
    {
        self::assertSame('a@x.com; b@y.com', EmailList::normalize('a@x.com,b@y.com;'));
        self::assertNull(EmailList::normalize(' ; '));
    }

    public function testValidosJuntaListasYDescartaLoQueNoEsEmail(): void
    {
        self::assertSame(
            ['cobranzas@x.com', 'pagos@x.com', 'envio@x.com'],
            EmailList::validos(['cobranzas@x.com; pagos@x.com', 'envio@x.com; SE CARGA POR TAD; cobranzas@x.com', null]),
        );
        self::assertSame([], EmailList::validos(['Victor : 11-3113-2111', '']));
    }

    public function testElValidadorDeClientesAceptaListasYRechazaTextoSuelto(): void
    {
        $base = ['razon_social' => 'Cliente SA', 'cuit' => '30-71140975-7'];

        $clean = ClienteValidator::validate($base + ['mail_envio_factura' => 'a@x.com; b@y.com'], false);
        self::assertSame('a@x.com; b@y.com', $clean['mail_envio_factura']);

        try {
            ClienteValidator::validate($base + ['mail_gestion_cobranza' => 'a@x.com; Mariana: +54 9 11 3126 2450'], false);
            self::fail('Se esperaba ValidationException');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('mail_gestion_cobranza', $e->getDetails());
        }
    }
}
