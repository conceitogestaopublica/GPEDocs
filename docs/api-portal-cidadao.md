# API do Portal do Cidadão (`api/portal/*`)

O **Portal do Cidadão** (Next.js, repositório `novo-portal-cidadao`) usa o GPE Docs como
**fonte única** de três coisas:

| O quê | Tabela | Quem edita |
|---|---|---|
| Carta de Serviços | `portal_categorias_servicos`, `portal_servicos` | a Prefeitura, em Configurações › Portal do Cidadão › Carta de Serviços |
| Cadastro do cidadão (e a senha dele) | `portal_cidadaos` | o próprio cidadão, pelo portal |
| Solicitações | `portal_solicitacoes` (+ processo no GPE Flow) | o cidadão abre; a Prefeitura atende em GPE Fluxos e Processos › Portal do Cidadão › Solicitações |

O cadastro é o mesmo da assinatura por link: **uma pessoa, um cadastro, uma senha**.

## Acesso

- **Município:** pelo endereço chamado (`ResolveTenant`), como todo o GPE Docs. Em desenvolvimento,
  `http://localhost:8090`.
- **UG:** parâmetro `ug` = `ugs.portal_slug`. Só UG ativa e com `portal_slug`; senão 404
  `{ "erro": "Unidade gestora não encontrada." }`.
- **Autenticação:** só o **token de plataforma** do portal (ADR-0033 do portal), em
  `Authorization: Bearer {jwt}`. JWT `EdDSA` de até 60 s, assinado com a chave do portal:
  cabeçalho `{"alg":"EdDSA","typ":"JWT","kid"}`, corpo `{"iss":"portal","aud":"gpedocs","mun","iat","exp"}`.
  - O GPE Docs busca a chave pública (`kid`) no JWKS da `jwks_url` da linha `portal` da tabela
    `plataformas` do landlord (produção: `https://admin-portal.gpecloud.com.br/.well-known/jwks.json`).
    Detalhes em `docs/integracao-externa.md`, *Chaves das plataformas*.
  - Confere `aud`, `exp - iat ≤ 60`, até 30 s de folga de relógio e `mun` = subdomínio do
    município do endereço chamado (`localhost` em desenvolvimento). Só `iss=portal` entra.
  - Qualquer outro token (inclusive de Sistema Integrado) → 401
    `{ "erro": "Token de plataforma inválido." }`; o motivo vai para o log.
- Envie `Accept: application/json`. Erros vêm como `{ "erro": "..." }` ou no formato de validação do
  Laravel (422).
- **Limite de tentativas:** fica no portal (por documento + município).

## Carta de Serviços

`GET /api/portal/catalogo?ug={slug}` → `{ ug, categorias[], servicos[] }`, só o que está
ativo/publicado.

- `categorias[].area`: `contribuinte` | `protocolo` | `servidor` | `transparencia` (vazio =
  protocolo). Define em que área do portal a categoria aparece.
- `servicos[].acao_fiscal`: tela de autoatendimento no tributário (`segunda_via`, `certidao`,
  `parcelamento`, `debitos`, ...). Com ação fiscal o serviço **não** vira solicitação.
- `servicos[].abre_processo`: o serviço tem tipo de processo + setor, então a solicitação abre o
  processo sozinha.
- `servicos[].formulario`: campos do assunto do serviço (vazio se não tem). Cada campo:
  `{ campo, tipo, rotulo, obrigatorio, opcoes[], formula, ajuda, ajuda_imagem_id }`.
  - `tipo`: `text`, `textarea`, `number`, `money`, `date`, `select` (escolher de `opcoes`),
    `cpf_cnpj` (o GED confere o dígito), `cep` (valor é objeto `{ cep, logradouro, numero,
    complemento, bairro, cidade, uf }` — preencher pelo ViaCEP), `email`, `telefone`, `checkbox`
    (obrigatório = tem de marcar), `calculo` (só mostrar: `formula` como `{qtd} * {valor}`, com
    + − * / e parênteses; o GED recalcula e ignora o que vier).
  - `ajuda_imagem_id`: imagem de ajuda em `GET ajuda-imagem/{id}` (com o token; o portal repassa ao
    navegador).
- `servicos[].documentos_exigidos`: `[{ indice, nome, obrigatorio, extensoes[] }]` — `extensoes`
  já vem limitado a pdf/jpg/jpeg/png.

## Cidadão

| Rota | Corpo | Resposta |
|---|---|---|
| `POST cidadaos/identificar` | `documento` | `{ existe, email_confirmado }` |
| `POST cidadaos` | `documento, nome, email, telefone?, senha (mín. 8)` | 201 `{ cidadao, email_mascarado, minutos }` + e-mail com código; 409 se já existe cadastro confirmado |
| `POST cidadaos/confirmar-email` | `documento, codigo` | `{ cidadao }` ou 422 |
| `POST cidadaos/reenviar-codigo` | `documento` | `{ email_mascarado, minutos }` |
| `POST cidadaos/autenticar` | `documento` **ou** `email`, `senha` | `{ cidadao }`; 401 genérico; 403 se o e-mail não foi confirmado |
| `POST cidadaos/senha/codigo` | `documento` | `{ email_mascarado, minutos }` — **igual** exista ou não o documento |
| `POST cidadaos/senha/redefinir` | `documento, codigo, senha` | `{ cidadao }` ou 422 |
| `GET cidadaos/{id}` | — | `{ cidadao }` |
| `PUT cidadaos/{id}` | `nome?, telefone?, nomes_anteriores?, endereco?, email?` | `{ cidadao, email_pendente? }` — ver "Meus dados" |
| `POST cidadaos/{id}/confirmar-email-novo` | `codigo` | `{ cidadao }` ou 422 |
| `GET cidadaos/{id}/caixa?ug={slug}` | — | `{ itens[] }` — ver "Caixa" |
| `POST cidadaos/{id}/excluir` | — | `{ resultado: "apagado" \| "anonimizado" }`; 404 já excluído ou inexistente — ver "Exclusão da conta" |
| `POST cidadaos/identificar-externo` | `provedor` (`govbr`\|`google`), `documento` **ou** `email` | `{ cidadao }` ou 404 |
| `POST cidadaos/certificado/desafio` | — | `{ desafio, hash, algoritmo }` |
| `POST cidadaos/certificado/autenticar` | `desafio, cert_pem, assinatura_b64` | `{ cidadao }`; 404 `{ erro, documento, nome }` sem cadastro; 422 `{ erro }` |

- `documento`: CPF ou CNPJ, com ou sem máscara; gravado só com dígitos, conferido com dígito
  verificador. Cadastros antigos com máscara são encontrados.
- Código: 6 dígitos, por e-mail, vale 15 minutos, uso único (guardado como sha256).
- Um cadastro que nunca confirmou o e-mail é **retomado** por um novo `POST cidadaos` do mesmo
  documento — quem desistiu no meio não fica trancado.
- **Usuário do GPE Docs** (servidor, funcionário) sem cadastro de cidadão: `identificar` responde
  `existe: true` e `autenticar` aceita a senha de usuário (CPF ou e-mail). No primeiro acesso nasce
  o cidadão ligado a ele (`portal_cidadaos.user_id`); daí em diante a senha conferida é a do
  usuário, e redefinir a senha pelo portal troca as duas. Uma pessoa, uma senha.
  - O usuário precisa ter **CPF/CNPJ** (11 ou 14 dígitos): é a chave do cidadão. Sem ele, o e-mail
    e a senha entram no GPE Docs, mas **não** no portal.
  - Usuário **suspenso** (`suspenso_em`) não entra, nem o cadastro de cidadão ligado a ele. O
    servidor `somente_portal` entra (o acesso dele é justamente pelo portal).
  - Pelo documento, a senha é conferida contra todas as contas do CPF (a interna e o servidor
    primeiro; pode haver um usuário `externo` criado pela integração, com senha aleatória). O
    cidadão fica ligado à conta cuja senha conferiu.
- `cidadao`: `{ id, nome, documento, email, telefone, email_confirmado, servidor, nomes_anteriores, endereco }` — nunca senha nem token. `servidor`: ligado a usuário vindo do RH (só ele abre a Área do Servidor e os serviços da área "servidor"). `nomes_anteriores`: lista (pode ser vazia). `endereco`: `{ cep, logradouro, numero, complemento, bairro, municipio, uf }` ou `null`.
- `POST cidadaos` também aceita `nomes_anteriores[]` e `endereco{}` (opcionais).
- **Desenvolvimento:** com `APP_ENV=local` e `PORTAL_API_ECO_CODIGO=true`, as respostas que
  enviam código trazem `codigo_dev` (o e-mail local vai só para o log). Nunca em produção.

### Exclusão da conta (`POST cidadaos/{id}/excluir`)

O titular excluiu a conta pelo portal ou pelo app (LGPD art. 18, VI; exigência das lojas de apps).
O portal só chama depois de confirmar a senha. `CidadaoPortalService::excluir`:

- **Sem registro** em nome da pessoa (`REGISTROS_DO_CIDADAO`: solicitações como titular ou
  procurador, eventos, assinaturas, recursos do e-SIC, inscrições no PSS, avaliações) → a linha é
  **apagada** (`apagado`).
- **Com registros** → fica só **nome e CPF/CNPJ**, como autor deles (retenção legal). Saem e-mail
  (vira `excluido-{id}@conta-excluida.invalid`), senha (aleatória), telefone, endereço, nomes
  anteriores, códigos e `user_id`; `ativo = false` e `excluido_em` (`anonimizado`).
- Cadastro excluído some de `porDocumento`/`porLogin` (escopo `naoExcluido`), da assinatura por
  link e da ressincronização de contatos: o mesmo CPF e e-mail podem fazer um cadastro novo, em
  outra linha.
- O contato da base única com `origem = portal` perde e-mail, celular, telefone, endereço e campos;
  de outra origem, só é desligado. Nome e documento ficam.
- Usuário do GPE Docs (servidor) continua usuário: a senha dele não muda.

### Meus dados (`PUT cidadaos/{id}`)

- Só os campos enviados mudam. CEP gravado só com dígitos; UF em maiúsculas.
- **CPF/CNPJ não muda:** `documento` diferente do cadastro → 422 (igual ao cadastro é ignorado).
- **Nome:** trocar o nome guarda o anterior em `nomes_anteriores` (nome civil alterado).
- **E-mail:** o novo fica **pendente**: o cadastro segue com o antigo e vai um código de 6 dígitos
  (15 min) para o **novo**; a resposta traz `email_pendente: { email_mascarado, minutos }`. Só
  `POST cidadaos/{id}/confirmar-email-novo` com o código troca o e-mail. E-mail já usado por
  outro cadastro → 422.

### Entrada sem senha

- **gov.br / Google** (`identificar-externo`): o portal já conferiu a identidade no provedor (OIDC)
  e manda o CPF (gov.br) ou o e-mail (Google). Pelo e-mail só acha cadastro com e-mail
  confirmado. Usuário do GPE Docs sem cadastro de cidadão ganha o cadastro ligado a ele, como na
  senha.
- **Certificado ICP-Brasil** (e-CPF ou e-CNPJ, pela Web PKI no navegador do cidadão):
  1. `certificado/desafio` devolve `desafio` (token assinado, vale 2 min, **uso único**) e `hash`
     (SHA-256 em base64) — o navegador assina o `hash` com `signHash` (SHA-256);
  2. `certificado/autenticar` com o `desafio` de volta, o certificado (`cert_pem`: PEM ou base64
     DER, como a Web PKI devolve) e a assinatura em base64. Confere a assinatura, a validade e a
     cadeia até a AC Raiz ICP-Brasil com LCR, e acha o cadastro pelo CPF/CNPJ do certificado.
     Sem cadastro: 404 com `documento` e `nome` do titular, para o portal abrir o cadastro já
     preenchido.

### Caixa (`GET cidadaos/{id}/caixa?ug={slug}`)

O que a Prefeitura mandou ao cidadão, mais recente primeiro:
`itens[]: { tipo, titulo, numero, data, situacao, link }`.

- `tipo: "oficio"` — ofícios eletrônicos da UG enviados para o e-mail **confirmado** do cadastro;
  `situacao` `Lido`/`Não lido`; `link` = página pública de rastreio do ofício.
- `tipo: "assinatura"` — documentos enviados para assinatura por link ao CPF do cadastro (no
  município); `situacao` `Aguardando a sua assinatura`/`Assinado`/`Recusado`/`Prazo encerrado`;
  `link` = `/assinar/{token}`.

## Solicitações

Sempre com `ug` e `cidadao_id` (o portal só informa o id do cidadão autenticado na sessão dele).

| Rota | O que faz |
|---|---|
| `GET solicitacoes` | lista do cidadão — como titular **ou** como procurador (até 200, mais recentes primeiro) |
| `POST solicitacoes` | `servico` (slug), `descricao`, `telefone_contato?`, `email_contato?`, `anexos?` (até 3 `{ nome, conteudo }` em base64; PDF/JPG/PNG, 10 MB), `dados_formulario?`, `documentos_exigidos?` → 201; abre o processo se o serviço tiver tipo + setor (formulário e anexos vão junto); avisa por e-mail; 403 em serviço da área "servidor" para quem não é servidor |
| `GET solicitacoes/{codigo}` | detalhe: descrição, resposta, processo (`numero_protocolo`, `status`) e eventos |
| `POST solicitacoes/{codigo}/cancelar` | cancela (422 se já finalizada) |
| `POST solicitacoes/{codigo}/recurso` | **e-SIC:** recurso contra a resposta do pedido de acesso à informação (LAI art. 15): `motivo` → 201 `{ recurso: { instancia, decidir_ate } }`; 422 `{ erro }` quando não cabe (fora dos 10 dias, recurso já pendente, 2ª instância já decidida, 1ª provida) |

**Recurso no e-SIC:** o detalhe (`GET solicitacoes/{codigo}`) traz `processo.recurso_esic` nos
pedidos de acesso à informação — `recursos[]` (`instancia`, `motivo`, `interposto_em`, `decidir_ate`,
`decisao`, `decisao_rotulo`, `fundamentacao`, `decidido_em`), `pode_recorrer`, `instancia` (1 ou 2),
`recorrer_ate` e `motivo` (por que não cabe). Mostre o botão "Recorrer" quando `pode_recorrer`; cabe
em até 10 dias da resposta (1ª instância) ou da decisão não provida/provida em parte (2ª instância).
O recebimento e cada decisão também chegam como eventos da solicitação.

**Por procuração:** no `POST solicitacoes`, `cidadao_id` é o **titular** (outorgante) e
`procurador_cidadao_id` é quem protocola (o cidadão logado; a procuração vai nos anexos). Os dois
veem, acompanham e podem cancelar. Lista e detalhe trazem `titular: { id, nome }` e
`procurador: { id, nome } | null`; o evento "criada" registra o procurador como autor.

**Formulário e documentos do assunto** (serviço com `formulario`/`documentos_exigidos` no catálogo):

- `dados_formulario`: objeto `{ campo: valor }` com as chaves de `formulario[].campo` (o `cep` é o
  objeto do endereço). Validado com as mesmas regras da abertura no GED; erro vem no formato de
  validação do Laravel (422) com chaves `dados_formulario.<campo>`.
- `documentos_exigidos`: `[{ indice, nome, conteudo }]` (base64) — `indice` é o do catálogo. Sem um
  obrigatório ou com tipo fora de `extensoes` (conferido pelo conteúdo) → 422 `{ erro }`.
- Cada arquivo até 10 MB; avulsos + exigidos juntos até 30 MB.
- O processo recebe o formulário (com o cálculo feito no GED) e os documentos com o nome do
  documento na frente ("Cópia do RG — rg.pdf"), também quando o cidadão não é usuário do GED.

A solicitação é registrada pelo mesmo serviço do portal embutido (`RegistrarSolicitacaoService`),
e o andamento do processo volta sozinho para ela (`SincronizarPortalCidadaoService`).

## Entidades (`GET ugs`)

`{ ugs: [{ slug, nome, gestora_id, categoria }] }`: as UGs ativas com `portal_slug`, na ordem do cadastro (a
primeira costuma ser a prefeitura).

- `gestora_id`: a gestora do gpe2 de que a UG foi importada (`legado_orgao_id`, preenchido por
  `docs:importar-estrutura`); `null` se a UG nasceu no GPE Docs. O app liga a unidade escolhida à
  entidade por ele.
- `categoria`: a do tipo da UG (tabela `ug_tipos`: `prefeitura`, `camara`, `autarquia`, `fundacao`,
  `rpps`, `mista`), a mesma do GPE2 (`gestora_tipo.categoria`). Vem do `docs:importar-estrutura` ou do
  campo **Tipo** da UG; o padrão é a Prefeitura. O portal usa para o título ("Câmara Municipal").
- Para publicar uma UG (ex.: a Câmara), dê a ela um `portal_slug` em **Configurações › Unidades
  Gestoras**.
- As listas do Diário Oficial e dos atos (`diario/calendario`, `diario/dia`, `diario/busca`, `atos`)
  são da UG do parâmetro `ug`. A edição e os PDFs, pelo id, valem para qualquer UG do portal.

## Licenciamento ambiental

Sempre com `ug`; requerimento e licenças também com `cidadao_id`. Só funciona depois que o município
escolhe, em **GPE Fluxos › Meio ambiente › Configurar licenciamento**, o serviço da Carta que recebe o
requerimento (com assunto e setor) e cadastra as atividades e os documentos exigidos.

| Rota | O que faz |
|---|---|
| `GET ambiental/atividades` | `modalidades` (`LP`, `LI`, `LO`, `LAS`, `LOC`, `RENOVACAO`), `atividades[]` (`id`, `codigo`, `descricao`, `unidade`, `potencial`) e `disponivel` |
| `GET ambiental/enquadramento?atividade_id=&porte_valor=&modalidade=` | `porte`, `potencial`, `classe` (1 a 6) e `documentos[]` exigidos (`nome`, `obrigatorio`, `extensoes`) — o **índice** na lista é o `indice` do envio; 422 `{ erro }` quando a modalidade não cabe (LAS só nas classes 1 e 2) |
| `POST ambiental/requerimentos` | `modalidade`, `atividade_id`, `porte_valor`, `empreendimento_nome`, `empreendimento_endereco`, `descricao`, `empreendedor_nome?`, `empreendedor_documento?` (padrão: o cidadão), `documentos[]` `{ indice, nome, conteudo }` (base64, mesmas regras dos documentos exigidos), `licenca_anterior?` (número, para **renovação**) → 201 `{ solicitacao: { codigo, processo, classe, comprovante_url } }`; o acompanhamento é o da solicitação |
| `GET ambiental/licencas` | licenças do cidadão (pelo CPF/CNPJ do empreendedor ou pelas solicitações dele): `numero`, `modalidade`, `situacao`, `valida_ate`, `empreendimento`, `pode_renovar`, `verificacao_url` |

A licença emitida tem PDF com QR que abre a verificação pública `GET /ambiental/licencas/{codigo}` (sem login).

## Configurar um município

1. `php artisan tenant:migrate --tenant={id}`.
2. Dar um `portal_slug` a cada UG publicada.
3. Autenticação: nada por município. Basta, uma vez, a `jwks_url` da linha `portal` na tela
   *Plataformas* do GPE2 (local: `http://172.17.0.1:3001/.well-known/jwks.json`).
4. Na Carta de Serviços, indicar a área de cada categoria e a ação fiscal dos serviços de
   autoatendimento.
5. Para trazer a Carta de outro portal: exportar no portal
   (`node prisma/scripts/exportar-catalogo.mjs --municipio=X --saida=carta.json`) e importar aqui
   (`docker exec -i app-docs php artisan portal:importar-carta --tenant={id} --ug={portal_slug} < carta.json`).
   Não sobrescreve o que existe (`--sobrescrever` força). Serviço de solicitação só abre processo
   depois de ganhar tipo de processo e setor na Carta.
