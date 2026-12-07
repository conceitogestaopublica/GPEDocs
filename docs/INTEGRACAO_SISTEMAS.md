# Integração do GPE Docs com o gpe2 e o Tributário

Manual de configuração para a equipe de implantação e suporte. Explica, lado a lado, o que se configura no GPE Docs, no gpe2 e no Tributário para que os dois sistemas enviem documentos e PDFs ao GPE Docs.

Este documento não traz tokens nem senhas. O GPE2 não usa nenhum: ele se autentica com a chave da plataforma (ADR-0033 do portal). Só o Tributário ainda usa um token, gerado no GPE Docs e passado por canal seguro.

## 1. Como a integração funciona

O GPE Docs é o acervo e o assinador. O gpe2 e o Tributário não guardam a versão oficial dos documentos: eles enviam o PDF ao GPE Docs pela API de integração.

| Sistema | O que envia | Para quê | Volta alguma coisa? |
| --- | --- | --- | --- |
| gpe2 | Empenhos, liquidações, pagamentos e relatórios (ex.: balancetes), em PDF | Coletar a assinatura digital dos responsáveis | Sim: o GPE Docs avisa o gpe2 (webhook) quando a assinatura termina ou é recusada |
| Tributário | Anexos e PDFs dos módulos (certidões, fotos, documentos do contribuinte) | Arquivar no acervo, sem assinatura | Não |

A segurança é diferente para cada um:

- **gpe2: token de plataforma.** Cada chamada leva um token assinado com a chave do GPE2, válido por 60 segundos. O GPE Docs confere com a chave pública do GPE2, que lê no landlord. O aviso de volta vai assinado do mesmo jeito, com a chave do GPE Docs. Nada é digitado nem copiado entre as telas: as chaves ficam na tela **Plataformas** do painel landlord do GPE2. Configuração e problemas: `novo-portal-cidadao/docs/configurar-integracao-entre-plataformas.md`.
- **Tributário: token de API** de Sistema Integrado, gerado no GPE Docs e enviado em toda chamada (`Authorization: Bearer <token>`). Sem ele, ou com ele errado, o GPE Docs responde 401. Sistema Integrado é o meio dos sistemas de terceiros; o código `gpe2` é reservado e não entra por ele.

A UG de destino (Prefeitura, Câmara...): o gpe2 manda a **gestora** (`gestora_id`), e o GPE Docs acha a UG ligada a ela (`legado_orgao_id`, preenchido pelo `docs:importar-estrutura`). O Tributário manda o **código da UG**.

## 2. Antes de começar

Tenha em mãos:

1. O endereço do GPE Docs do município (ex.: `https://santoantoniodoamparo.gpedocs.com.br`).
2. Acesso de administrador ao GPE Docs, ao gpe2 (perfil com acesso a Configurações) e ao servidor do Tributário (para editar o `.env`).
3. A integração entre plataformas já configurada uma vez para todos os municípios (tela **Plataformas** do landlord do GPE2, `GED_URL_TEMPLATE` no GPE2 e `GPE2_URL_TEMPLATE` no GPE Docs).
4. As UGs do GPE Docs ligadas às gestoras do GPE2 (`docs:importar-estrutura`) e, para o Tributário, o código da UG: **GPE Config → Estrutura → Unidades Gestoras**. Em Santo Antônio do Amparo:

| Código | Unidade Gestora |
| --- | --- |
| UG-001 | Câmara Municipal |
| UG-002 | Município (Prefeitura) |
| UG-003 | Casa da Cultura |

## 3. Lado do GPE Docs

### 3.1 Cadastrar o Tributário e gerar o token

Só para o Tributário (e outros sistemas de terceiros). O gpe2 não tem cadastro aqui.

1. Entre no GPE Docs como administrador.
2. Abra **GPE Config → Integrações → Sistemas Integrados**.
3. Se o sistema ainda não estiver na lista, clique em **Novo Sistema** e preencha:
   - **Código**: `tributario` (sem acento, minúsculo). Não pode ser alterado depois. `gpe2` é recusado.
   - **Nome**: ex.: "Tributário — Gestão da Receita".
   - **Descrição**: o que o sistema envia e um contato técnico.
4. Ao salvar, o GPE Docs mostra o **token de API**. Copie na hora: ele **só aparece uma vez**. Se perder, use **Regenerar** (o valor antigo deixa de valer imediatamente; atualize o Tributário em seguida).
5. Confira que o sistema está **Ativo**. Sistema inativo recebe 401 em todas as chamadas.

Um cadastro antigo com o código `gpe2` não serve mais para nada: pode ser excluído.

### 3.2 Tipos documentais

Todo documento chega com o nome de um **tipo documental**, e ele precisa existir e estar ativo no GPE Docs. Caso contrário o GPE Docs recusa o envio com 422 ("Tipo documental não cadastrado").

1. Abra **GPE Docs → Administração → Tipos Documentais**.
2. Cadastre os tipos que cada sistema vai usar, com o nome **exatamente igual** ao configurado do outro lado:
   - gpe2: um tipo por lançamento configurado (ex.: "Empenho", "Liquidação", "Pagamento") e um por relatório (ex.: "Balancete da Despesa").
   - Tributário: o tipo informado em `GED_TIPO_DOCUMENTAL` (sugestão: "Anexo Tributário").

### 3.3 Pastas (opcional)

O gpe2 pode indicar a pasta de destino. O campo se chama "código da pasta" no gpe2, mas o GPE Docs procura a pasta pelo **nome**, na UG do envio, sem diferenciar maiúsculas de minúsculas. Se usar, crie as pastas em **GPE Docs → Documentos → Repositório** e informe no gpe2 o nome exato de cada uma. Se a pasta não existir, ou o campo ficar vazio, o documento fica na raiz do acervo da UG.

### 3.4 Acompanhar os avisos enviados

Na mesma tela de Sistemas Integrados, a aba **Webhooks** lista cada aviso que o GPE Docs mandou, inclusive os do gpe2: endereço, conteúdo, resposta do outro sistema e erros. É o primeiro lugar a olhar quando o gpe2 diz que não recebeu a conclusão de uma assinatura.

## 4. Lado do gpe2

Tudo é feito pela tela, por gestora. Entre no gpe2 já na gestora que será configurada (ex.: Município).

### 4.1 Configuração geral

Abra **Configuração → Integrações → GPE Docs (Assinatura Digital)**, aba **Configuração Geral**:

| Campo | O que colocar |
| --- | --- |
| Integração ativa | Ligado |
| Tipo documental padrão | Opcional |
| Responsável (CPF) | Opcional |

Não há endereço, UG, token nem segredo: o endereço sai de `GED_URL_TEMPLATE` e a UG, da gestora. Salve e clique em **Testar ligação**.

Repita para cada gestora que vai enviar documentos (Câmara, autarquias...).

### 4.2 Tipos documentais (lançamentos)

Aba **Tipos Documentais → Novo**, um registro por tipo de lançamento:

| Campo | O que colocar |
| --- | --- |
| Tipo de lançamento | Empenho, Reforço, Anulação, Liquidação, Pagamento... |
| Nome no GPE Docs | Nome do tipo documental cadastrado no GPE Docs (item 3.2) |
| Pasta (opcional) | Nome da pasta no GPE Docs (item 3.3) |
| Ordem de assinatura | **Livre** (qualquer ordem) ou **Sequencial** (na ordem dos responsáveis) |
| Responsáveis | Quem assina: Ordenador de Despesas, Contador, Liquidante, Pagador, Controlador Interno, Tesoureiro, Responsável. Use as setas para definir a ordem |

### 4.3 Relatórios

Aba **Relatórios → Novo**, para relatórios que precisam de assinatura (ex.: balancetes):

| Campo | O que colocar |
| --- | --- |
| Relatório | Relatório do gpe2 |
| Slug | Identificador curto, só letras, números e `_` (ex.: `bal_despesa`) |
| Nome no GPE Docs | Tipo documental no GPE Docs |
| Pasta (template) | Opcional, aceita variáveis. Ex.: `Balancete/{ano}` |
| Nome do documento (template) | Ex.: `{slug}_{mes:02}_{ano}` |
| Número externo (template) | Identificador único do documento. Ex.: `{slug}_{mes:02}_{ano}` |
| Ordem de assinatura | Livre ou Sequencial |

### 4.4 Como o usuário envia

Configurado, o envio é feito na própria rotina. Em **Contabilidade → Empenhos**, por exemplo, a coluna **Assinatura** tem o botão **Opções GPE Docs**, com a ação **Enviar**; enquanto ninguém assinou, ele também permite **Enviar nova versão**. A mesma coluna mostra a situação e, depois de enviado, leva ao documento no GPE Docs. Quando todos assinam, o GPE Docs avisa o gpe2 e a situação muda sozinha.

## 5. Lado do Tributário

A configuração fica no arquivo `.env` do backend (`gpd-web-tribut-rio`). Não há tela.

```
ARQUIVO_STORAGE_DESTINO=ged
GED_BASE_URL=https://santoantoniodoamparo.gpedocs.com.br
GED_API_TOKEN=<token de API do sistema tributario no GPE Docs>
GED_TIPO_DOCUMENTAL=Anexo Tributário
GED_UG_CODIGO=UG-002
```

| Variável | O que faz |
| --- | --- |
| `ARQUIVO_STORAGE_DESTINO` | `ged` manda os arquivos ao GPE Docs. Qualquer outro valor (ou vazio) guarda em disco local, sem integração |
| `GED_BASE_URL` | Endereço do GPE Docs, sem barra no fim |
| `GED_API_TOKEN` | Token de API do sistema `tributario` |
| `GED_TIPO_DOCUMENTAL` | Tipo documental de todos os arquivos enviados; precisa existir no GPE Docs (item 3.2) |
| `GED_UG_CODIGO` | Código da UG usado quando não há município no contexto (ver a pendência 9.1) |

Depois de editar, **reinicie o backend** e confira o log da subida: deve aparecer `Arquivos no GED (<endereço>)`. Se `ARQUIVO_STORAGE_DESTINO=ged` estiver ligado sem URL ou sem token, o backend **não para**: grava os arquivos em disco e registra um aviso no log. Nesse caso, nada chega ao GPE Docs até a configuração ser completada.

O Tributário não usa webhook: ele só arquiva, sem assinatura. Para abrir um arquivo, ele mesmo busca o conteúdo no GPE Docs.

## 6. Endereços: produção e ambiente local

Em produção, cada sistema usa o endereço público do outro. No ambiente local em Docker é diferente: dentro de um container, `localhost` é o próprio container, não a máquina.

| Quem chama | Produção | Local (Docker) |
| --- | --- | --- |
| gpe2 → GPE Docs (`GED_URL_TEMPLATE` no gpe2) | `https://{municipio}.gpedocs.com.br` | `http://host.docker.internal:8090` |
| Tributário → GPE Docs (`GED_BASE_URL`) | `https://<municipio>.gpedocs.com.br` | `http://localhost:8090` se o backend roda direto na máquina; `http://host.docker.internal:8090` se roda em container |
| GPE Docs → gpe2 (aviso de assinatura; `GPE2_URL_TEMPLATE` no GPE Docs) | `https://{municipio}.maatgpecloud.com.br` | endereço do gpe2 que funcione dentro do Docker (ex.: `http://host.docker.internal:8080`) |

Em produção com HTTPS, mantenha a verificação de certificado ligada no gpe2 (`GPEDOCS_VERIFY_SSL=true`, que é o padrão).

## 7. Testar a conexão

**gpe2:** use **Testar ligação** na tela do gpe2 (seção 4.1) e o botão **Testar** da tela Plataformas do landlord.

**Tributário:** teste o token direto na API. A consulta abaixo procura um documento que não existe, de propósito. A resposta diz se o token está certo:

```
curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \
  https://<endereco-do-gpe-docs>/api/integracoes/documentos/teste-conexao
```

| Resposta | Significado |
| --- | --- |
| 404 `Documento não encontrado para este sistema.` | Conexão e token **corretos** |
| 401 `Token inválido, expirado ou sistema inativo.` | Token errado, regenerado ou sistema inativo no GPE Docs |
| Erro de conexão ou tempo esgotado | Endereço errado, firewall ou GPE Docs fora do ar |

Depois, o teste completo:

1. **gpe2**: envie um empenho de teste. Confira no GPE Docs (**Assinaturas** e **Repositório**) que ele chegou, assine e veja a situação mudar no gpe2. Se não mudar, olhe a aba **Webhooks** (item 3.4).
2. **Tributário**: anexe um arquivo em qualquer módulo. Confira no **Repositório** do GPE Docs, na UG configurada, um documento do tipo "Anexo Tributário".

## 8. Problemas comuns

| Sintoma | Causa provável | O que fazer |
| --- | --- | --- |
| 401 em todas as chamadas do gpe2 | Chave da plataforma trocada ou ilegível, relógio do servidor errado | Tela Plataformas do landlord: **Testar**; ver "Se der errado" no guia da integração entre plataformas |
| 401 em todas as chamadas do Tributário | Token errado, regenerado ou sistema inativo | Confira o sistema em Sistemas Integrados; regenere e atualize o Tributário |
| 422 `Nenhuma UG ligada à gestora ...` | A UG do GPE Docs não está ligada à gestora do gpe2 | Rode o `docs:importar-estrutura` do município no GPE Docs |
| 422 `UG não encontrada: ...` | Código da UG diferente do cadastrado no GPE Docs | Use o código exato da tela de Unidades Gestoras (ex.: `UG-002`). No Tributário, ver pendência 9.1 |
| 422 `Tipo documental não cadastrado: ...` | Nome do tipo diferente, ou tipo inativo | Cadastre no GPE Docs com o nome idêntico (acentos e maiúsculas contam) |
| Documento assinado, mas o gpe2 continua "aguardando" | O aviso não chegou ao gpe2 | Aba Webhooks no GPE Docs: veja o erro. Confira `GPE2_URL_TEMPLATE` no GPE Docs e reenvie o aviso |
| Aviso chega, mas o gpe2 rejeita (401) | O gpe2 não conseguiu conferir a chave do GPE Docs | Tela Plataformas do landlord: **Testar** o GPE Docs |
| Erro de certificado (SSL) | Certificado inválido ou vencido no GPE Docs | Corrija o certificado. Não desligue a verificação em produção |
| Tributário não envia nada e não dá erro | `ARQUIVO_STORAGE_DESTINO` diferente de `ged`, ou falta `GED_BASE_URL`/`GED_API_TOKEN` (os arquivos vão para o disco) | Veja o log da subida do backend, ajuste o `.env` e reinicie |

## 9. Pendências conhecidas

### 9.1 Tributário envia o subdomínio no lugar do código da UG

O Tributário manda como UG o **subdomínio do município** (ex.: `santoantoniodoamparo`), e só usa `GED_UG_CODIGO` quando não há município no contexto. O GPE Docs procura a UG pelo código exato (ex.: `UG-002`) e recusa o arquivo com 422 `UG não encontrada: santoantoniodoamparo`. Isso foi testado na API do GPE Docs.

Até corrigir, o arquivamento do Tributário no GPE Docs **não funciona** no caminho normal (com município). Há dois caminhos de correção, a decidir:

- **No Tributário** (recomendado): usar `GED_UG_CODIGO` quando definido e só cair no subdomínio quando ele estiver vazio.
- **No GPE Docs**: aceitar também o subdomínio do município como apelido da UG principal.


## 10. Referência rápida da API

Todas as rotas exigem `Authorization: Bearer <token>` (token de plataforma do gpe2 ou token de API do Tributário) e respondem em JSON.

| Método e rota | Uso |
| --- | --- |
| `POST /api/integracoes/documentos` | Enviar documento para assinatura (gpe2) |
| `GET /api/integracoes/documentos/{numero}` | Consultar situação e assinaturas |
| `GET /api/integracoes/documentos/{numero}/pdf-assinado` | Baixar a cópia para impressão (padrão) ou, com `?arquivo=original`, o original assinado |
| `POST /api/integracoes/documentos/{numero}/versao` | Substituir o PDF antes de alguém assinar |
| `POST /api/integracoes/documentos/{numero}/cancelar` | Cancelar o documento |
| `POST /api/integracoes/documentos/{numero}/reenviar-webhook` | Reenviar o aviso de conclusão |
| `POST /api/integracoes/arquivos` | Arquivar sem assinatura (Tributário) |
| `GET /api/integracoes/arquivos/{id}/conteudo` | Baixar um arquivo arquivado |

O `{numero}` é o número externo que o próprio sistema definiu no envio.
