<?php

declare(strict_types=1);

/*
| Confiança entre as plataformas (portal, GPE2 e GPE Docs) — ADR-0033 do portal.
|
| Cada plataforma assina as chamadas que faz com a própria chave Ed25519 (token JWT EdDSA de
| até 60 s) e confere as que recebe com a chave pública de quem chamou. Nada por município.
|
| As chaves NÃO ficam aqui nem no .env: ficam na tabela `plataformas` do landlord (migration e
| tela no GPE2; ver App\Services\Plataforma\ChavesPlataforma). O GPE Docs é a linha `gpedocs`.
|
| sistema_origem: o código de Sistema Integrado que cada plataforma grava nos documentos. O GPE2
|   continua gravando o de sempre (`gpe2`), para o histórico não se dividir. Esse código fica
|   reservado: um Sistema Integrado com ele não entra mais na API (o GPE2 entra só por JWT).
| gpe2_url_template / gpe2_webhook: para onde vai o aviso de assinatura dos documentos que o GPE2
|   mandou com o token de plataforma. {municipio} = subdomínio do município no GPE Docs.
*/
return [
    'nome' => 'gpedocs',

    'sistema_origem' => [
        'gpe2' => 'gpe2',
    ],

    'gpe2_url_template' => env('GPE2_URL_TEMPLATE', 'https://{municipio}.maatgpecloud.com.br'),
    // Rota que o GPE2 já tem (routes/web.php: webhooks.gpedocs.receber).
    'gpe2_webhook' => '/webhooks/gpedocs/receber',
];
