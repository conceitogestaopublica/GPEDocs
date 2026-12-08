# Integração do GPE Docs com o gpe2 e o Tributário

Manual de configuração para implantação e suporte. Mostra o que se configura em cada sistema para que o gpe2 e o Tributário enviem PDFs ao GPE Docs.

Este documento não traz tokens nem senhas.

## 1. Como funciona

O GPE Docs é o acervo e o assinador. O gpe2 e o Tributário enviam o PDF ao GPE Docs pela API de integração (`/api/integracoes/*`).

| Sistema | O que envia | Para quê | Autenticação | Aviso de volta |
| --- | --- | --- | --- | --- |
| gpe2 | Empenhos, liquidações, pagamentos e relatórios (ex.: balancetes) | Coletar assinaturas | Token de plataforma | Sim (webhook), quando cada um assina, recusa ou todos terminam |
| Tributário | Anexos, PDFs e fotos dos módulos | Arquivar, sem assinatura | Token de API (Sistema Integrado) | Não |

- **Token de plataforma (gpe2):** JWT curto assinado com a chave do gpe2. As chaves ficam na tabela `plataformas` do landlord, geridas na tela **Plataformas** do painel landlord do gpe2. Nada é copiado entre telas. Detalhes técnicos: `docs/integracao-externa.md`. Configuração geral: `novo-portal-cidadao/docs/configurar-integracao-entre-plataformas.md`.
- **Token de API (Tributário):** gerado no GPE Docs e enviado em toda chamada (`Authorization: Bearer <token>`). O código `gpe2` é reservado e não pode ser um Sistema Integrado.

**UG de destino:** o gpe2 manda a gestora (`gestora_id`) e o GPE Docs usa a UG ligada a ela (`ugs.legado_orgao_id`, preenchido por `docs:importar-estrutura`). O Tributário manda o código da UG (`ug_codigo`).

## 2. Antes de começar

1. Endereço do GPE Docs do município (ex.: `https://santoantoniodoamparo.gpedocs.com.br`).
2. Acesso de administrador ao GPE Docs, ao gpe2 (Configurações) e ao servidor do Tributário (`.env`).
3. Integração entre plataformas configurada (uma vez para todos os municípios): tela **Plataformas** do landlord, `GED_URL_TEMPLATE` no gpe2 e `GPE2_URL_TEMPLATE` no GPE Docs.
4. UGs do GPE Docs ligadas às gestoras do gpe2 (`docs:importar-estrutura`).
5. Para o Tributário, o código da UG em **GPE Config → Estrutura → Unidades Gestoras** (ex.: `UG-002` = Prefeitura).

## 3. No GPE Docs

### 3.1 Cadastrar o Tributário

Só para o Tributário e outros sistemas de terceiros.

1. **GPE Config → Integrações → Sistemas Integrados → Novo Sistema**.
2. **Código:** `tributario` (minúsculo, sem acento; não muda depois). **Nome** e **Descrição** livres.
3. Ao salvar, aparece o **token de API**. Copie na hora: ele só aparece uma vez. **Regenerar** cria outro e invalida o anterior.
4. Deixe o sistema **Ativo** (inativo recebe 401).

Pelo terminal: `php artisan ged:sistema-cadastrar tributario "Tributário"`.

### 3.2 Tipos documentais

Todo envio traz o nome de um tipo documental, que precisa existir e estar ativo (senão, 422 `Tipo documental não cadastrado`).

Em **GPE Docs → Administração → Tipos Documentais**, cadastre com o nome **idêntico** ao do outro sistema:

- gpe2: um por lançamento (ex.: "Empenho", "Liquidação", "Pagamento") e um por relatório (ex.: "Balancete da Despesa").
- Tributário: o `tipoDocumental` do `GED_TENANTS` (padrão "Anexo Tributário").

### 3.3 Pastas (opcional)

O gpe2 pode indicar a pasta. O GPE Docs procura pelo **nome** da pasta na UG do envio, sem diferenciar maiúsculas. Sem pasta, ou pasta inexistente, o documento fica na raiz da UG. Crie as pastas em **GPE Docs → Documentos → Repositório**.

### 3.4 Avisos enviados

Na tela Sistemas Integrados, a aba **Webhooks** lista cada aviso enviado (inclusive os do gpe2): endereço, conteúdo, resposta e erro. Dá para reenviar dali.

## 4. No gpe2

Tudo pela tela, por gestora. Entre no gpe2 na gestora que será configurada.

### 4.1 Configuração geral

**Configurações → Integrações → GPE Docs**, aba **Configuração Geral**:

| Campo | Valor |
| --- | --- |
| Integração ativa | Ligado |
| Tipo documental padrão no GED | Opcional |
| CPF do responsável pelos envios | Opcional |

Não há endereço, UG nem token: o endereço vem de `GED_URL_TEMPLATE` e a UG, da gestora. Salve e clique em **Testar ligação**. Repita para cada gestora que envia documentos.

### 4.2 Tipos documentais (lançamentos)

Aba **Tipos Documentais → Novo**, um por tipo de lançamento:

| Campo | Valor |
| --- | --- |
| Tipo de lançamento | Empenho, Reforço, Anulação, Liquidação, Pagamento... |
| Nome no GPE Docs | Tipo documental do GPE Docs (3.2) |
| Pasta (opcional) | Nome da pasta no GPE Docs (3.3) |
| Ordem de assinatura | **Livre** ou **Sequencial** |
| Responsáveis | Quem assina (Ordenador de Despesas, Contador, Liquidante, Pagador, Controlador Interno, Tesoureiro, Responsável), na ordem das setas |

### 4.3 Relatórios

Aba **Relatórios → Novo**, para relatórios que precisam de assinatura:

| Campo | Valor |
| --- | --- |
| Relatório | Relatório do gpe2 |
| Slug | Letras, números e `_` (ex.: `bal_despesa`) |
| Nome no GPE Docs | Tipo documental |
| Pasta (template) | Opcional. Ex.: `Balancete/{ano}` |
| Nome do documento (template) | Ex.: `{slug}_{mes:02}_{ano}` |
| Número externo (template) | Único por documento. Ex.: `{slug}_{mes:02}_{ano}` |
| Ordem de assinatura | Livre ou Sequencial |

### 4.4 Envio pelo usuário

Na própria rotina. Ex.: em **Contabilidade → Empenhos**, coluna **Assinatura**, botão **Opções GPE Docs → Enviar** (e **Enviar nova versão** enquanto ninguém assinou). A coluna mostra a situação e leva ao documento no GPE Docs. A situação muda sozinha quando o GPE Docs avisa.

## 5. No Tributário

Configuração no `.env` do backend (`gpd-web-tribut-rio`), um GPE Docs por município. Município fora da lista grava em disco.

```
ARQUIVO_STORAGE_DESTINO=ged
GED_TENANTS='{"santoantoniodoamparo":{"baseUrl":"https://santoantoniodoamparo.gpedocs.com.br","token":"<token de API>","ugCodigo":"UG-002","tipoDocumental":"Anexo Tributário"}}'
```

| Item | O que é |
| --- | --- |
| `ARQUIVO_STORAGE_DESTINO` | `ged` liga o envio. Outro valor: tudo em disco |
| `GED_TENANTS` | JSON por subdomínio do município. Sem ele, nada vai ao GPE Docs |
| `baseUrl` | Endereço do GPE Docs, sem barra no fim |
| `token` | Token de API do sistema `tributario` (3.1) |
| `ugCodigo` | Código da UG no GPE Docs. **Informe sempre:** sem ele vai o subdomínio, e o GPE Docs responde 422 `UG não encontrada` |
| `tipoDocumental` | Opcional; padrão `GED_TIPO_DOCUMENTAL` ("Anexo Tributário") |

O JSON vai entre aspas simples (um `#` ou `$` no token quebra o valor). Reinicie o backend; o log da subida mostra `Arquivos no GED para: <municípios>`.

O Tributário não recebe webhook. Para abrir um arquivo, ele busca o conteúdo no GPE Docs.

Outra integração, no sentido contrário (o GPE Docs consulta imóvel, guia e alvará no Tributário): `docs/integracao-tributaria.md`.

## 6. Endereços

Em produção, cada sistema usa o endereço público do outro. Em Docker local, `localhost` é o próprio container: use o IP da máquina vista do container (`172.17.0.1`). Não use `host.docker.internal` entre gpe2 e GPE Docs: o município do token sai do endereço chamado, e com IP ou `localhost` ele vale `localhost`.

| Quem chama | Variável | Produção | Local |
| --- | --- | --- | --- |
| gpe2 → GPE Docs | `GED_URL_TEMPLATE` (gpe2) | `https://{municipio}.gpedocs.com.br` | `http://172.17.0.1:8090` |
| GPE Docs → gpe2 (aviso) | `GPE2_URL_TEMPLATE` (GPE Docs) | `https://{municipio}.maatgpecloud.com.br` | `http://172.17.0.1:8080` |
| Tributário → GPE Docs | `baseUrl` em `GED_TENANTS` | `https://<municipio>.gpedocs.com.br` | `http://localhost:8090` (backend na máquina) ou `http://172.17.0.1:8090` (em container) |

O aviso vai para `GPE2_URL_TEMPLATE` + `/webhooks/gpedocs/receber`. Em produção, mantenha `GPEDOCS_VERIFY_SSL=true` no gpe2 (padrão).

**nginx de produção:** o `/.well-known/jwks.json` do GPE Docs precisa da regra de `docker/nginx/producao-jwks.conf.exemplo` em cada bloco `server`. Sem ela, a regra que nega arquivos com ponto devolve 403 e o portal não confere as chamadas do GPE Docs.

## 7. Testar

**gpe2:** **Testar ligação** na tela do gpe2 (4.1) e **Testar** na tela Plataformas do landlord.

**Tributário:**

```
docker exec <api> node dist/src/shared/infrastructure/storage/testar-storage.cli.js <subdominio>             # mostra a configuração lida
docker exec <api> node dist/src/shared/infrastructure/storage/testar-storage.cli.js <subdominio> --executar # grava um arquivo e cancela
```

Ou teste só o token:

```
curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \
  https://<gpe-docs>/api/integracoes/documentos/teste-conexao
```

| Resposta | Significado |
| --- | --- |
| 404 `Documento não encontrado para este sistema.` | Token certo |
| 401 `Token inválido, expirado ou sistema inativo.` | Token errado, regenerado ou sistema inativo |
| Erro de conexão | Endereço errado, firewall ou GPE Docs fora do ar |

Teste completo:

1. **gpe2:** envie um empenho, confira em **Assinaturas** e **Repositório**, assine e veja a situação mudar no gpe2.
2. **Tributário:** anexe um arquivo e confira no **Repositório**, na UG configurada.

## 8. Problemas comuns

| Sintoma | Causa provável | O que fazer |
| --- | --- | --- |
| 401 em toda chamada do gpe2 | Chave da plataforma trocada ou ilegível; relógio do servidor errado | **Testar** na tela Plataformas; ver o guia da integração entre plataformas |
| 401 em toda chamada do Tributário | Token errado, regenerado ou sistema inativo | Confira em Sistemas Integrados; regenere e atualize `GED_TENANTS` |
| 422 `Nenhuma UG ligada à gestora ...` | UG do GPE Docs sem a gestora do gpe2 | Rode `docs:importar-estrutura` do município |
| 422 `UG não encontrada: ...` | Código da UG diferente do cadastrado | Use o código exato (ex.: `UG-002`) em `ugCodigo` |
| 422 `Tipo documental não cadastrado: ...` | Nome diferente ou tipo inativo | Cadastre com o nome idêntico (acentos e maiúsculas contam) |
| Assinado no GPE Docs, gpe2 "aguardando" | Aviso não chegou | Aba Webhooks: veja o erro, confira `GPE2_URL_TEMPLATE` e reenvie |
| gpe2 recusa o aviso (401) | gpe2 não conferiu a chave do GPE Docs | **Testar** o GPE Docs na tela Plataformas |
| `/.well-known/jwks.json` dá 403 | Falta a regra no nginx | Aplique `docker/nginx/producao-jwks.conf.exemplo` |
| Erro de certificado (SSL) | Certificado inválido ou vencido no GPE Docs | Corrija o certificado; não desligue a verificação |
| Tributário não envia e não dá erro | `ARQUIVO_STORAGE_DESTINO` ≠ `ged` ou município fora de `GED_TENANTS` | Veja o log da subida, ajuste o `.env` e reinicie |

## 9. API (resumo)

Todas exigem `Authorization: Bearer <token>` (token de plataforma do gpe2 ou token de API) e respondem em JSON. Contrato completo: `docs/integracao-externa.md`.

| Método e rota | Uso |
| --- | --- |
| `POST /api/integracoes/documentos` | Enviar para assinatura |
| `GET /api/integracoes/documentos/{numero}` | Situação e assinaturas |
| `GET /api/integracoes/documentos/{numero}/pdf-assinado` | Cópia para impressão (padrão) ou `?arquivo=original` |
| `POST /api/integracoes/documentos/{numero}/versao` | Trocar o PDF antes da primeira assinatura |
| `POST /api/integracoes/documentos/{numero}/cancelar` | Cancelar |
| `POST /api/integracoes/documentos/{numero}/reenviar-webhook` | Reenviar o aviso de conclusão |
| `POST /api/integracoes/pacotes/{codigo}/notificar` | E-mail único do pacote aos externos |
| `POST /api/integracoes/arquivos` | Arquivar sem assinatura (Tributário) |
| `GET /api/integracoes/arquivos/{id}/conteudo` | Baixar um arquivo arquivado |

`{numero}` é o número externo definido pelo próprio sistema no envio.
