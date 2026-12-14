<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Configuracao\IdentidadeVisualController;
use App\Models\Ug;
use App\Support\IdentidadeVisual;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * O brasão é do município (identidade visual); sem ele, vale o de uma UG, como antes. A tela de
 * acesso, o portal e o Diário Oficial pedem `/identidade/brasao` e recebem o do município.
 *
 * Precisa de Postgres migrado — ver o comentário de ExcluirContaCidadaoTest (mesmos comandos).
 */
class BrasaoDoMunicipioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.'.config('database.default').'.driver') !== 'pgsql') {
            $this->markTestSkipped('Precisa de Postgres migrado (ver ExcluirContaCidadaoTest).');
        }
        Storage::fake('documentos');
        DB::beginTransaction();
        DB::table('ged_identidade_visual')->delete();
        Ug::withoutGlobalScopes()->update(['brasao_path' => null]);
        IdentidadeVisual::esquecer();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function ugComBrasao(string $codigo): Ug
    {
        $path = "brasoes/{$codigo}.png";
        Storage::disk('documentos')->put($path, "png {$codigo}");

        return Ug::create(['codigo' => $codigo, 'nome' => "Entidade {$codigo}", 'ativo' => true, 'email_institucional' => "{$codigo}@example.com", 'brasao_path' => $path]);
    }

    /** Salva a identidade visual pela tela (o controller, com o mesmo pedido do formulário). */
    private function salvar(array $dados, array $arquivos = []): void
    {
        $req = Request::create('/configuracoes/identidade-visual', 'POST', $dados + ['cor' => '#0891b2'], [], $arquivos);
        $this->app->instance('request', $req);
        app(IdentidadeVisualController::class)->salvar($req);
    }

    private function servido(array $query = []): string
    {
        $this->app->instance('request', Request::create('/identidade/brasao', 'GET', $query));
        $resposta = app(IdentidadeVisualController::class)->brasao();
        ob_start();
        $resposta->sendContent();

        return (string) ob_get_clean();
    }

    public function test_sem_brasao_do_municipio_vale_o_da_primeira_ug_como_antes(): void
    {
        $this->ugComBrasao('02');
        $this->ugComBrasao('01');

        $this->assertSame('brasoes/01.png', IdentidadeVisual::brasaoPath());
        $this->assertSame('png 01', $this->servido());
        $this->assertNotNull(IdentidadeVisual::paraTela()['brasao_url']);
    }

    public function test_o_brasao_enviado_na_identidade_visual_vale_para_todas_as_ugs(): void
    {
        $ug = $this->ugComBrasao('01');
        $this->salvar([], ['brasao' => UploadedFile::fake()->image('brasao.png', 200, 240)]);

        $path = DB::table('ged_identidade_visual')->value('brasao_path');
        $this->assertNotNull($path);
        Storage::disk('documentos')->assertExists($path);
        $this->assertSame($path, IdentidadeVisual::brasaoPath());
        $this->assertSame(Storage::disk('documentos')->get($path), $this->servido());
        $this->assertSame(Storage::disk('documentos')->get($path), $this->servido(['proprio' => 1]));

        // Prévias da configuração: ?ug= é só o da UG.
        $this->assertSame('png 01', $this->servido(['ug' => '']));
        $this->assertSame('png 01', $this->servido(['ug' => $ug->id]));
    }

    public function test_salvar_sem_arquivo_mantem_e_remover_apaga_e_volta_ao_da_ug(): void
    {
        $this->ugComBrasao('01');
        $this->salvar([], ['brasao' => UploadedFile::fake()->image('brasao.png')]);
        $path = DB::table('ged_identidade_visual')->value('brasao_path');

        $this->salvar(['cor' => '#1d4ed8']);
        $this->assertSame($path, DB::table('ged_identidade_visual')->value('brasao_path'));

        $this->salvar(['remover_brasao' => '1']);
        $this->assertNull(DB::table('ged_identidade_visual')->value('brasao_path'));
        Storage::disk('documentos')->assertMissing($path);
        $this->assertSame('png 01', $this->servido());
    }

    public function test_so_imagem_e_aceita(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->salvar([], ['brasao' => UploadedFile::fake()->create('brasao.svg', 10, 'image/svg+xml')]);
    }
}
