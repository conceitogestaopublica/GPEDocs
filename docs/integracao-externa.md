# Integração com Sistemas Externos

API REST (`/api/integracoes/*`) para outros sistemas enviarem documentos ao GPE Docs, para
assinatura ou só para arquivar. Toda chamada leva `Authorization: Bearer <token>` e responde JSON.

Há dois tipos de token:

| Quem | Token | Onde se configura |
|---|---|---|
| GPE2 | Token de plataforma (JWT curto) | Tela *Plataformas* do painel landlord do GPE2 |
| Terceiros (tributário, RH...) | Token de API de Sistema Integrado | GPE Config › Integrações › Sistemas Integrados |

O portal do cidadão também usa token de plataforma, mas na API dele (`docs/api-portal-cidadao.md`).

## Token de API (terceiros)

Cadastre o sistema na tela **Sistemas Integrados** ou no terminal:

```bash
php artisan ged:sistema-cadastrar rh "RH - Recursos Humanos"
php artisan ged:sistema-cadastrar rh --regenerar-token   # invalida o anterior
```

O token (64 caracteres) aparece **uma única vez**. O GPE Docs guarda só o hash SHA-256. Também é
aceito no header `X-Api-Token`. Sistema inativo ou token errado → 401
`{ "erro": "Token inválido, expirado ou sistema inativo." }`. O código `gpe2` é reservado: não pode
ser cadastrado e um token com ele recebe 401.

## Token de plataforma (GPE2)

JWT `EdDSA` (Ed25519) de até 60 s, assinado pela plataforma que chama (ADR-0033 do portal).

- Cabeçalho `{"alg":"EdDSA","typ":"JWT","kid"}`; corpo `{"iss":"gpe2","aud":"gpedocs","mun","iat","exp"}`.
- O GPE Docs confere: chave pública de (`iss`, `kid`), `aud = gpedocs`, `exp - iat ≤ 60`, até 30 s de
  folga de relógio e `mun` = subdomínio do município do endereço chamado (`localhost` para localhost
  ou IP).
- Em `api/integracoes/*` só entra `iss=gpe2`. Falha → 401 `{ "erro": "Token de plataforma inválido." }`;
  o motivo vai para o log.
- Os documentos ficam com `sistema_origem = gpe2` e `plataforma_origem = gpe2`.
- A UG vem de `gestora_id` (a UG com `ugs.legado_orgao_id` igual, preenchido por `docs:importar-estrutura`).

### Chaves das plataformas

Nenhuma chave no `.env`. As chaves ficam na tabela `plataformas` do banco **landlord** (linhas
`portal`, `gpe2` e `gpedocs`), criada e gerida pelo GPE2 (tela *Plataformas*). O GPE Docs não tem
tela para isso.

| Chave | Como o GPE Docs obtém |
|---|---|
| Própria (`gpedocs`) | Gera na primeira vez que precisa. A semente fica cifrada com o `APP_KEY` do GPE Docs. `kid` = `gpedocs-AAAAMMDDhhmmss` |
| GPE2 | Direto da linha `gpe2` do landlord (cache 60 s) |
| Portal | Pelo JWKS da `jwks_url` da linha `portal` (cache 10 min). Produção: `https://admin-portal.gpecloud.com.br/.well-known/jwks.json` |

- `kid` desconhecido faz buscar de novo (no máximo uma vez por minuto por plataforma).
- **Troca:** quando o painel marca `trocar_solicitada_em`, o GPE Docs gera outra chave na próxima
  assinatura. A pública antiga continua aceita por 24 h.
- Se o `APP_KEY` mudar, a chave própria fica ilegível e as assinaturas falham (com log): peça a troca
  no painel do GPE2.

### Rotas sem município

Valem em qualquer endereço do GPE Docs, sem login:

| Rota | O que faz |
|---|---|
| `GET /.well-known/jwks.json` | `{"keys":[{"kty":"OKP","crv":"Ed25519","x","kid","use":"sig","alg":"EdDSA"}]}`: a pública atual e as anteriores válidas. `Cache-Control: public, max-age=300` |
| `GET /api/plataforma/ping` | "Testar ligação" do painel. Exige token de `portal` ou `gpe2` com `aud=gpedocs` no prazo (não confere `mun`) → `200 {"plataforma":"gpedocs","de":"<iss>"}`; senão 401 |

**nginx de produção:** inclua em cada bloco `server` a regra de
`docker/nginx/producao-jwks.conf.exemplo`. Sem ela, a regra que nega arquivos com ponto
(`location ~ /\.`) devolve 403 no JWKS.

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
| `ug_codigo` | sim* | Código da UG (ex.: `UG-001`). Não encontrada → 422 |
| `gestora_id` | sim* | Ou, sem `ug_codigo`: id da gestora no GPE2. A UG é a de `ugs.legado_orgao_id` igual; sem UG ligada → 422 |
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
| `callback_url` | não | Endereço dos avisos (webhook). Ignorado com token de plataforma |
| `pasta_codigo` | não | Nome da pasta na UG (sem diferenciar maiúsculas). Sem pasta: raiz da UG |
| `sequencial` | não | `true`: cada signatário só assina depois dos de ordem menor |
| `signatarios[].signature_position` | não | `{ page, x, y, w, h }`: onde vai o carimbo |

**Resposta `201`:**

```json
{
  "id": 42,
  "numero_externo": "2026/000123",
  "sistema_origem": "rh",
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

O mesmo `numero` de um documento não cancelado não cria outro: a resposta é `200` com o
documento existente e `"reenvio": true`. Depois de cancelado, o número pode ser usado de novo.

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
| *(padrão)* ou `impressao` | **cópia para impressão** — com os quadros/carimbos de quem assinou, tarja e termo; selada pela prefeitura quando há e-CNPJ | mostrar e imprimir |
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

### Webhook (avisos de assinatura)

O GPE Docs faz `POST` no `callback_url` do documento a cada evento:

| evento | quando | campos extras |
|---|---|---|
| `assinatura.individual` | um signatário assinou | `tipo_assinatura`, `signatario_id`, `cpf`, `assinado_em`, `todas_assinadas`; no externo, `externo: true` e `signatario_nome` |
| `assinatura.recusada` | um signatário recusou | `cpf`, `motivo`, `recusado_em` (e `signatario_id` ou, no externo, `signatario_nome`) |
| `assinatura.todas_concluidas` | todos assinaram (uma vez) | `concluido_em` |

**Corpo** (campos comuns + os extras do evento):

```json
{
  "evento": "assinatura.todas_concluidas",
  "sistema_origem": "rh",
  "numero_externo": "2026/000123",
  "documento_id": 42,
  "enviado_em": "2026-05-02T18:30:00-03:00",
  "visualizacao_url": "https://docs.exemplo.gov.br/documentos/42",
  "pdf_assinado_url": "https://docs.exemplo.gov.br/documentos/42/download",
  "pdf_impressao_url": "https://docs.exemplo.gov.br/documentos/42/download?copia=impressao",
  "pdf_original_url": "https://docs.exemplo.gov.br/documentos/42/download",
  "concluido_em": "2026-05-02T18:30:00-03:00"
}
```

**Headers:** `Content-Type: application/json`, `X-GpeDocs-Sistema`, `X-GpeDocs-Evento` e a
autenticação, que depende de quem enviou o documento:

| Origem | Endereço | Autenticação |
|---|---|---|
| Terceiro | `callback_url` do envio | `X-GpeDocs-Signature: sha256=<HMAC-SHA256 do corpo>` com o `WEBHOOK_SECRET` do sistema |
| GPE2 | `GPE2_URL_TEMPLATE` (com o subdomínio do município) + `/webhooks/gpedocs/receber` | `Authorization: Bearer <jwt>` com `iss=gpedocs`, `aud=gpe2`, `mun` = primeira parte do host chamado e `sha` = SHA-256 do corpo em base64url. Sem HMAC |

- Resposta esperada: `2xx` em até 10 s (mais 2 tentativas, com 500 ms entre elas).
- O GPE2 recebe todos os eventos. Para terceiros, o cadastro tem o filtro `eventos_assinatura`
  (vazio = todos; sem tela para editar).
- Todo envio fica registrado na aba **Webhooks** de Sistemas Integrados, de onde pode ser reenviado.
- O `WEBHOOK_SECRET` aparece **uma única vez** no cadastro. **Regenerar webhook secret** (na tela)
  troca só ele, sem mexer no token.

**Conferir o HMAC:**

```php
// PHP
$body = file_get_contents('php://input');
$esperada = 'sha256=' . hash_hmac('sha256', $body, $WEBHOOK_SECRET);
if (! hash_equals($esperada, $_SERVER['HTTP_X_GPEDOCS_SIGNATURE'] ?? '')) {
    http_response_code(401);
    exit('Assinatura invalida');
}
```

```javascript
// Node.js
const crypto = require('crypto');
const esperada = 'sha256=' + crypto.createHmac('sha256', WEBHOOK_SECRET).update(req.rawBody).digest('hex');
if (! crypto.timingSafeEqual(Buffer.from(esperada), Buffer.from(req.headers['x-gpedocs-signature']))) {
    return res.status(401).send('Assinatura invalida');
}
```

## Fluxo de uso

1. Cadastrar o sistema e guardar o token (terceiros) ou configurar a plataforma (GPE2).
2. Cadastrar no GPE Docs os tipos documentais usados (ex.: "Empenho", "Liquidação").
3. Para cada documento: `POST /api/integracoes/documentos` com o PDF em base64 e os CPFs.
   O GPE Docs cria documento, solicitação e assinaturas e avisa os signatários.
4. Os signatários assinam no GPE Docs (servidores) ou pelo link (externos).
5. O GPE Docs manda os avisos (webhook); o sistema de origem atualiza a situação.

## Outras rotas

| Rota | O que faz |
|---|---|
| `POST /api/integracoes/documentos/{numero_externo}/cancelar` | `motivo` (obrigatório). Cancela documento e solicitações; 409 se já cancelado |
| `POST /api/integracoes/arquivos` | Arquiva **sem assinatura** (qualquer tipo de arquivo): `tipo`, `ug_codigo` ou `gestora_id`, `numero`, `nome`, `arquivo_base64`, `mime_type`, `extensao?`, `pasta_codigo?`, `descricao?`, `classificacao?`, `metadados?`. Mesmo `numero` = nova versão do mesmo documento (200); novo → 201 |
| `GET /api/integracoes/arquivos/{id}/conteudo` | Conteúdo da versão atual do arquivo |
| `POST /api/integracoes/tributario/eventos` | Eventos do sistema tributário (`docs/integracao-tributaria.md`) |

## Segurança e limites

- Cada sistema só vê e altera os documentos que ele mesmo enviou (`sistema_origem`).
- Use HTTPS em produção. Só `tributario/eventos` tem limite na aplicação (120/min); para o resto,
  limite no proxy (nginx).
- `documentos` aceita só PDF. Tipo documental e UG precisam existir antes.
- Signatário sem `externo: true` e sem usuário no GPE Docs vira usuário `externo` com senha
  aleatória (precisa definir senha para entrar).
