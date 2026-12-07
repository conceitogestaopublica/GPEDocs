# Integração com Sistemas Externos

API REST para sistemas externos (GPE, RH, Patrimônio, etc) enviarem
documentos para assinatura digital + arquivamento no GPE Docs.

## Cadastro

Cada sistema externo **de terceiros** precisa estar cadastrado e ter um API token (o GPE2 e o
portal não: entram pelo token de plataforma, abaixo). Use:

```bash
php artisan ged:sistema-cadastrar gpe "GPE - Sistema de Gestao Publica"
```

O token é exibido **uma única vez** no console. Guarde-o.
Para regenerar: `--regenerar-token` (invalida o anterior).

## Autenticação

Todas as requisições da API exigem o header:

```
Authorization: Bearer {seu_token_de_64_chars}
```

### Token de plataforma (GPE2)

O **GPE2** entra **só** com o token de plataforma (ADR-0033 do portal): um JWT `EdDSA` de até 60 s,
assinado com a chave dele, no mesmo `Authorization: Bearer`. Não há Sistema Integrado nem token por
município para ele: o código `gpe2` é reservado (não pode ser cadastrado, e um token de Sistema
Integrado com esse código recebe 401). O Sistema Integrado fica para **terceiros** (o tributário,
por exemplo).

- Cabeçalho `{"alg":"EdDSA","typ":"JWT","kid"}`; corpo `{"iss":"gpe2","aud":"gpedocs","mun","iat","exp"}`.
- O GPE Docs confere a assinatura com a chave pública de (`iss`, `kid`), `aud = gpedocs`,
  `exp - iat ≤ 60`, até 30 s de folga de relógio e `mun` = subdomínio do município do endereço
  chamado (`localhost` em desenvolvimento).
- Só `iss=gpe2` entra em `api/integracoes/*` (o portal tem a API dele). Falha → 401
  `{ "erro": "Token de plataforma inválido." }`; o motivo vai só para o log.
- Os documentos ficam com `sistema_origem = gpe2` (o código de sempre: o histórico não se divide)
  e `plataforma_origem = gpe2`.

### Chaves das plataformas

Nada no `.env`. As chaves ficam na tabela `plataformas` do banco **landlord** (uma linha por
plataforma: `portal`, `gpe2`, `gpedocs`), criada pela migration do GPE2 e gerida no painel landlord
do GPE2 (*Plataformas*). O GPE Docs não tem tela para isso; ele:

- **gera a própria chave** (linha `gpedocs`) na primeira vez que precisa assinar ou publicar, com
  a linha travada para não gerar duas. A semente Ed25519 fica cifrada com o `APP_KEY` do GPE Docs
  (o GPE2 não a abre) e nunca sai por rota nenhuma. O `kid` é `gpedocs-AAAAMMDDhhmmss`;
- **troca a chave** quando o painel do GPE2 marca `trocar_solicitada_em`: na próxima vez que for
  assinar, gera outra, põe a pública antiga em `anteriores` (aceita por mais 24 h) e limpa o pedido;
- marca `ultimo_uso_em` ao assinar, no máximo uma vez por minuto;
- lê a pública do **GPE2** direto da linha `gpe2` do landlord (cache 60 s) e a do **portal** pelo
  JWKS da `jwks_url` da linha `portal` (cache 10 min). `kid` desconhecido faz buscar de novo, no
  máximo uma vez por minuto por plataforma. Valem a atual e as `anteriores` não vencidas.

Se o `APP_KEY` do GPE Docs mudar, a chave dele fica ilegível e as assinaturas falham (com log): peça
a troca da chave no painel do GPE2.

### Rotas sem município

Valem em qualquer endereço do GPE Docs (não resolvem o tenant), sem sessão e sem login:

| Rota | O que faz |
|---|---|
| `GET /.well-known/jwks.json` | `{"keys":[{"kty":"OKP","crv":"Ed25519","x","kid","use":"sig","alg":"EdDSA"}, ...]}` — a pública atual e as anteriores válidas, com `Cache-Control: public, max-age=300`. Sem chave ainda, gera. |
| `GET /api/plataforma/ping` | "Testar ligação" do painel: exige `Bearer` de outra plataforma conhecida (`portal` ou `gpe2`) com `aud=gpedocs` e no prazo (não confere `mun`) → `200 {"plataforma":"gpedocs","de":"<iss>"}`; senão 401. Não devolve dado nenhum. |

## Endpoints

### `POST /api/integracoes/documentos`

Envia um documento para assinatura.

**Body (JSON):**

```json
{
  "tipo": "Empenho",
  "ug_codigo": "UG-001",
  "numero": "2026/000123",
  "nome": "Empenho 2026/000123 - Fornecedor X",
  "descricao": "Empenho de aquisicao de material de escritorio",
  "metadados": {
    "valor": 5000.00,
    "fornecedor": "Fornecedor X Ltda",
    "cnpj_fornecedor": "00.000.000/0001-00",
    "dotacao_orcamentaria": "02.04.04.122.1001.2003.339030"
  },
  "pdf_base64": "JVBERi0xLjQKJ...",
  "signatarios": [
    { "cpf": "12345678900", "ordem": 1, "email": "ordenador@municipio.gov.br" },
    { "cpf": "98765432100", "ordem": 2 }
  ],
  "callback_url": "https://gpe.exemplo.com/webhooks/assinatura",
  "pasta_codigo": "EMPENHOS"
}
```

**Campos:**

| campo | obrigatório | descrição |
|---|---|---|
| `tipo` | sim | Nome do tipo documental cadastrado no GPE Docs (ex: "Empenho", "Liquidação") |
| `ug_codigo` | sim* | Código da UG destinatária (multi-tenant) |
| `gestora_id` | sim* | *Ou*, sem `ug_codigo`: id da gestora no GPE2. A UG é a importada dela (`ugs.legado_orgao_id`); sem UG ligada → 422 |
| `numero` | sim | Número externo no sistema de origem (ex: "2026/000123") |
| `nome` | sim | Nome de exibição |
| `descricao` | não | Texto livre |
| `metadados` | não | Objeto JSON com chave/valor — exibido no GPE Docs |
| `pdf_base64` | sim | PDF codificado em base64 |
| `signatarios` | sim | Array com pelo menos 1 signatário (CPF + ordem opcional) |
| `signatarios[].cpf` | sim | CPF (com ou sem máscara) |
| `signatarios[].ordem` | não | Inteiro 1+ — define ordem sequencial de assinatura |
| `signatarios[].email` | não | E-mail do signatário (opcional). No externo, recebe o link de assinatura |
| `signatarios[].externo` | não | `true` = signatário de fora da prefeitura (cidadão, empresa, fornecedor): assina **por link**, com cadastro (ver abaixo) |
| `signatarios[].nome` | se `externo` | Nome completo do signatário externo |
| `signatarios[].telefone` | não | Celular do externo (informativo) |
| `responsavel_cpf` | se todos forem externos | CPF do servidor que envia — vira autor do documento e solicitante (recebe as notificações). Sem ele, o autor é o 1º signatário interno |
| `callback_url` | não | URL para webhook após todas as assinaturas concluídas |
| `pasta_codigo` | não | Nome da pasta de arquivamento no GPE Docs |

**Resposta `201`:**

```json
{
  "id": 42,
  "numero_externo": "2026/000123",
  "sistema_origem": "gpe",
  "tipo": "Empenho",
  "ug": "UG-001",
  "pasta": "EMPENHOS",
  "url_visualizacao": "https://docs.exemplo.gov.br/documentos/42",
  "solicitacao_id": 17,
  "signatarios": [
    { "id": 81, "cpf": "12345678900", "ordem": 1 },
    { "id": 82, "cpf": "98765432100", "ordem": 2 }
  ],
  "criado_em": "2026-05-02T17:30:00-03:00"
}
```

#### Signatário externo (assinatura por link)

Para quem **não é usuário do GPE Docs** (fornecedor, contribuinte, cidadão), envie o
signatário com `"externo": true`, nome e CPF (o CPF precisa ser válido):

```json
"responsavel_cpf": "12345678900",
"signatarios": [
  { "cpf": "52998224725", "externo": true, "nome": "Maria Fornecedora da Silva",
    "email": "maria@fornecedor.com.br", "ordem": 1 }
]
```

Na resposta, cada externo traz o link de assinatura — o sistema de origem pode
mandá-lo por WhatsApp/SMS além do e-mail que o GPE Docs já envia:

```json
"signatarios": [
  { "id": 4, "cpf": "52998224725", "ordem": 1, "externo": true,
    "link_assinatura": "https://docs.exemplo.gov.br/assinar/WLODCa1r2VYO..." }
]
```

Como o externo assina:

1. abre o link (vale 30 dias, ou até o `prazo` da solicitação);
2. entra com CPF e senha ou faz um cadastro rápido — **o CPF tem de ser o do convite** —
   e confirma o e-mail com um código de 6 dígitos;
3. vê o PDF, posiciona/redimensiona/gira o carimbo e confirma com a senha;
4. o PDF carimbado ("Assinado digitalmente por… CPF… código de verificação") fica no
   GPE Docs como versão oficial — o mesmo `pdf-assinado` desta API.

Em solicitação `sequencial`, o externo só recebe o e-mail (e só consegue assinar) quando
chegar a vez dele. O webhook `assinatura.individual` do externo traz `externo: true` e
`signatario_nome`. A consulta (`GET .../{numero}`) mostra `link_assinatura` enquanto
pendente e `codigo_verificacao` depois de assinado; o código é conferido em
`/verificar/codigo/{codigo}`.

#### Pacote: vários documentos num link só

Para mandar vários documentos ao mesmo externo (ex.: os empenhos do dia de um fornecedor)
sem gerar um e-mail e um link por documento, envie em cada chamada o mesmo código de pacote:

```json
"pacote": "EMPENHOS-2026-10-23",
"pacote_titulo": "Empenhos de 23/10/2026"
```

Os documentos com o mesmo `pacote` (do mesmo sistema) entram no mesmo link de cada externo
(`link_pacote` na resposta). O e-mail sai na primeira chamada e no máximo um a cada
10 minutos depois — a página do link sempre mostra a lista atualizada.

Para o e-mail sair **uma vez, com a lista completa**, envie cada documento do lote com
`"notificar": false` e, no fim, chame:

```
POST /api/integracoes/pacotes/{codigo}/notificar
→ 200 { "pacote": "EMPENHOS-2026-10-23", "emails_enviados": 2 }
```

Só recebe e-mail quem já tem algum documento na vez (em ordem, os demais recebem quando
chegar a vez deles). Lá o externo abre
cada documento ou usa **"Assinar todos"** (confirma que conferiu e digita a senha uma vez).
No "Assinar todos", se o signatário veio com `signature_position`, o carimbo vai nesse
quadro; senão, na parte de baixo da última página.

Para **servidores** (ordenador, contador…) não é preciso nada na API: os documentos caem nos
pendentes de cada um no GPE Docs, onde ele marca vários e usa **"Assinar selecionados"**
(simples com CPF ou ICP A1 com certificado e senha uma vez).

Assinatura por link só vale para PDF. É assinatura eletrônica com identificação por
cadastro (CPF + e-mail confirmado + senha), IP, data/hora e hash — **não** é ICP-Brasil.

### `POST /api/integracoes/documentos/{numero_externo}/versao`

Envia uma **nova versão** do PDF (substitui o anterior) **antes de qualquer assinatura**.
Bloqueado com `409 Conflict` se já houver assinatura ou recusa registrada.

**Body:**

```json
{
  "pdf_base64": "JVBERi0xLjQKJ...",
  "comentario": "Correcao no valor"
}
```

**Resposta `200`:**

```json
{
  "numero_externo": "2026/000123",
  "versao_atual": 2,
  "tamanho": 248391,
  "visualizacao_url": "..."
}
```

### `POST /api/integracoes/documentos/{numero_externo}/reenviar-webhook`

Reenvia o webhook `assinatura.todas_concluidas` para o `callback_url` original.
Útil quando o sistema externo perdeu o callback (queda, indisponibilidade).

Só funciona se todas as assinaturas já foram concluídas.

**Resposta `200`:**

```json
{ "sucesso": true, "mensagem": "Webhook reenviado com sucesso." }
```

### `GET /api/integracoes/documentos/{numero_externo}`

Consulta o status de um documento já enviado (útil pra polling antes do webhook).

**Resposta `200`:**

```json
{
  "id": 42,
  "numero_externo": "2026/000123",
  "status": "rascunho",
  "solicitacao": "em_andamento",
  "assinaturas": [
    { "cpf": "12345678900", "ordem": 1, "status": "assinado", "assinado_em": "2026-05-02T18:00:00-03:00" },
    { "cpf": "98765432100", "ordem": 2, "status": "pendente", "assinado_em": null }
  ],
  "todas_assinadas": false,
  "callback_executado": false,
  "pdf_assinado_url": "https://docs.exemplo.gov.br/documentos/42/download",
  "pdf_impressao_url": "https://docs.exemplo.gov.br/documentos/42/download?copia=impressao",
  "pdf_original_url": "https://docs.exemplo.gov.br/documentos/42/download",
  "visualizacao_url": "https://docs.exemplo.gov.br/documentos/42"
}
```

### `GET /api/integracoes/documentos/{numero_externo}/pdf-assinado`

Todo documento assinado tem **dois arquivos**:

| `?arquivo=` | arquivo | uso |
|---|---|---|
| *(padrão)* ou `impressao` | **cópia para impressão** — com os quadros/carimbos de quem assinou, tarja e termo; selada pela prefeitura quando há e-CNPJ | mostrar e imprimir (o que esta rota sempre entregou) |
| `original` | **original assinado** — o PDF com todas as assinaturas digitais ICP-Brasil, sem desenho | guardar como prova; conferir em validar.iti.gov.br |

As assinaturas digitais ficam só no original: desenhar o quadro no arquivo
depois de assinado invalidaria as assinaturas anteriores.

| situação | resposta |
|---|---|
| todos assinaram | `200`, o PDF |
| ainda há assinatura pendente | `409` |
| pendente, com `?parcial=1` | `200`, a **versão atual**, com os quadros de quem já assinou, para o sistema de origem mostrar o andamento |
| ninguém assinou ainda | `404` |
| documento cancelado | `410` |

### Webhook de callback

Se `callback_url` for fornecido no `POST /documentos`, o GPE Docs faz `POST` no callback
em vários eventos do ciclo de vida das assinaturas:

| evento | quando dispara | payload extra |
|---|---|---|
| `assinatura.individual` | Cada vez que **um** signatário assina | `tipo_assinatura`, `signatario_id`, `cpf`, `assinado_em`, `todas_assinadas` |
| `assinatura.recusada` | Signatário **recusou** assinar | `signatario_id`, `cpf`, `motivo`, `recusado_em` |
| `assinatura.todas_concluidas` | **Todas** as assinaturas concluídas (final) | `concluido_em`, `pdf_assinado_url` |

O sistema externo pode optar por receber só alguns eventos via campo `eventos_assinatura`
no admin de Sistemas Integrados (default: todos).

Todos os webhooks têm o **mesmo formato** com identificação do evento no body e header:

**Headers:**

```
Content-Type: application/json
X-GpeDocs-Sistema: gpe
X-GpeDocs-Evento: assinatura.todas_concluidas
X-GpeDocs-Signature: sha256=a3f8b2c4d5e6...    (HMAC-SHA256 do body)
```

**Body do webhook:**

```json
{
  "sistema_origem": "gpe",
  "numero_externo": "2026/000123",
  "documento_id": 42,
  "status": "assinado",
  "todas_assinadas": true,
  "concluido_em": "2026-05-02T18:30:00-03:00",
  "pdf_assinado_url": "https://docs.exemplo.gov.br/documentos/42/download",
  "visualizacao_url": "https://docs.exemplo.gov.br/documentos/42"
}
```

O sistema externo deve responder com `2xx` em até 10s (com 2 retries de 500ms).

**Validação da assinatura HMAC** (recomendado):

```php
// PHP
$body = file_get_contents('php://input');
$assinaturaEsperada = 'sha256=' . hash_hmac('sha256', $body, $WEBHOOK_SECRET);
$assinaturaRecebida = $_SERVER['HTTP_X_GPEDOCS_SIGNATURE'] ?? '';
if (! hash_equals($assinaturaEsperada, $assinaturaRecebida)) {
    http_response_code(401);
    exit('Assinatura invalida');
}
```

```javascript
// Node.js
const crypto = require('crypto');
const expected = 'sha256=' + crypto
    .createHmac('sha256', WEBHOOK_SECRET)
    .update(req.rawBody)
    .digest('hex');
if (! crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(req.headers['x-gpedocs-signature']))) {
    return res.status(401).send('Assinatura invalida');
}
```

**Documento do GPE2:** o aviso vai para o GPE2 do município (`GPE2_URL_TEMPLATE` com o
subdomínio do tenant + `/webhooks/gpedocs/receber`), não para o `callback_url` do corpo, e **só
com o token de plataforma**, nunca com HMAC: `Authorization: Bearer <jwt>` assinado pela chave do
GPE Docs (`iss=gpedocs`, `aud=gpe2`, `mun` = primeira parte do host chamado, e `sha` = SHA-256 do
corpo cru em base64url). `X-GpeDocs-Sistema` e `X-GpeDocs-Evento` continuam. Todos os eventos são
enviados. O documento guarda a origem em `ged_documentos.plataforma_origem` (`php artisan
tenant:migrate`); os documentos `gpe2` de antes do token de plataforma (sem essa coluna
preenchida) também passam a receber o aviso com o JWT, no `callback_url` que tinham. O HMAC
(`X-GpeDocs-Signature`) fica para os sistemas de terceiros.

O `WEBHOOK_SECRET` é exibido **uma única vez** no cadastro/regeneração do sistema —
guarde com o mesmo cuidado que o API token. Pode ser regenerado independentemente do
API token (`POST /sistemas-integrados/{id}/regenerar-webhook-secret`).

## Fluxo de uso

1. **Cadastro inicial** (uma vez): `php artisan ged:sistema-cadastrar gpe "..."` → guarda o token
2. **Cadastrar tipos documentais** que o sistema vai usar (ex: "Empenho", "Liquidação", "Pagamento") com `sistema_origem='gpe'` no admin
3. **Para cada documento gerado**:
   - GPE gera o PDF com assinatura visual (cabeçalho, dados, espaços de assinatura)
   - GPE chama `POST /api/integracoes/documentos` com PDF em base64 + lista de CPFs
   - GPE Docs cria documento + solicitação + assinaturas + envia notificações aos signatários
   - Signatários acessam GPE Docs (`/flow/aguardando-assinatura` ou `/assinaturas`) e assinam digitalmente
   - Após última assinatura, GPE Docs faz webhook no `callback_url`
   - GPE atualiza no seu banco que o doc foi assinado

## Segurança

- Token é armazenado como **SHA-256 hash** — nunca exibido após cadastro
- HTTPS obrigatório em produção (validado via APP_URL)
- Rate limiting recomendado via reverse proxy (nginx) — não implementado na app
- Cada sistema só pode consultar/atualizar seus próprios documentos (filtra por `sistema_origem`)

## Limitações conhecidas

- PDFs apenas (mime fixo `application/pdf`)
- Tipo documental precisa estar cadastrado **previamente** no admin (não cria automaticamente)
- UG e Pasta resolvidas por código/nome (case-insensitive) — precisam existir
- Signatários novos viram `User` com `tipo=externo` e senha aleatória (precisam definir senha pra logar)
