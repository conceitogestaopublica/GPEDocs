<?php

namespace Tests\Unit;

use App\Models\Notificacao;
use PHPUnit\Framework\TestCase;

/** Pedido de assinatura leva à ação de assinar, não à visualização do documento (relato 02/12/2026). */
class NotificacaoDestinoTest extends TestCase
{
    private function n(string $tipo, ?string $refTipo, ?int $refId): Notificacao
    {
        return (new Notificacao)->forceFill(['tipo' => $tipo, 'referencia_tipo' => $refTipo, 'referencia_id' => $refId]);
    }

    public function test_pedido_de_assinatura_abre_a_tela_de_assinar(): void
    {
        $this->assertSame('/assinaturas?assinar=42', $this->n('assinatura_pendente', 'documento', 42)->destino());
    }

    public function test_outros_avisos_de_documento_continuam_na_visualizacao(): void
    {
        $this->assertSame('/documentos/42', $this->n('assinatura_realizada', 'documento', 42)->destino());
        $this->assertNull($this->n('assinatura_pendente', 'documento', null)->destino());
    }
}
