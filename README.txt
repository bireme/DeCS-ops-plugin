Palavras-chave DeCS — OPS 3.5.0.4 — versão 1.2.1.0

Atualização pela interface do OPS (plugin já instalado):
1. Preserve config.inc.php com a seção [decs] api_key já configurada.
2. Faça backup da pasta plugins/generic/decsKeywords inteira.
3. Configurações > Website > Plugins > Plugins Instalados > Palavras-chave
   DeCS: clique na seta ao lado do nome e em "Atualizar".
4. Envie decsKeywords-1.2.1.0.tar.gz e salve. O OPS substitui a pasta do
   plugin. "Enviar um novo plugin" recusa o pacote, porque o plugin já está
   instalado. Se o OPS acusar falta de permissão, a pasta do plugin não
   pertence ao usuário do servidor web: use a atualização manual.
5. Recarregue o formulário. O plugin permanece ativado.

Atualização manual (na pasta raiz do OPS; troque www-data pelo usuário do
servidor web):
  sudo rm -rf plugins/generic/decsKeywords   (depois do backup)
  sudo tar xzf decsKeywords-1.2.1.0.tar.gz -C plugins/generic
  sudo chown -R www-data:www-data plugins/generic/decsKeywords
  sudo -u www-data php lib/pkp/tools/installPluginVersion.php plugins/generic/decsKeywords/version.xml
  Reinicie o PHP-FPM ou o Apache para limpar o OPcache.

Novidades da 1.2.1.0:
- Termos que começam com o texto digitado aparecem primeiro, os mais curtos
  antes: "home" traz Homens no topo, e não termos compostos com
  homeopático no meio.
- O termo exato aparece primeiro mesmo para palavras muito comuns
  ("saude" traz Saúde) e quando é sinônimo ("cancer" traz Neoplasias).

Novidades da 1.2.0.0:
- Busca por prefixo (serviço quickterm): "deng" e "febre amar" já trazem
  sugestões; sinônimos são convertidos no descritor preferido.
- Até 15 sugestões, ordenadas por relevância.
- Busca somente a partir de 3 letras.
- Chave rejeitada pelo DeCS não é registrada no log.
Novidades da 1.1.1.0: Enter logo após digitar não apaga mais o texto; consulta
o DeCS imediatamente e seleciona o descritor exato, ou mostra a lista com um
aviso abaixo do campo. Ver "Funcionamento" e os testes 6 a 8.

A chave e o config.inc.php não são incluídos no pacote.

Funcionamento:
- Campo nativo estendido pelo componente field-decs-keywords.
- Aguarda 500 ms sem digitar antes de consultar e só consulta com pelo menos
  3 letras ou números (MIN_QUERY_LENGTH no PHP e no JS). Enter com menos de 3
  mostra o aviso "Digite pelo menos 3 letras...".
- Cancela consultas anteriores e descarta respostas de termos/idiomas antigos.
- Limpa sugestões antigas assim que o texto muda.
- Aceita somente sugestões da consulta atual na interface e impede nomes
  duplicados, sem distinguir maiúsculas e minúsculas.
- Busca por prefixo no serviço DeCS quickterm: cada palavra digitada pode estar
  incompleta ("deng" encontra Dengue; "febre amar" encontra Febre Amarela).
  O texto é enviado em minúsculas, sem acentos, com hífens e pontuação
  trocados por espaço e com $ no fim, exigências do serviço.
- Termos encontrados por sinônimo são convertidos no descritor preferido pelo
  serviço get-tree ("febre da dengue" sugere Dengue). O identificador NLM é
  gravado como antes. Descritores resolvidos ficam 24 h no cache do OPS.
- Faz duas consultas quickterm em paralelo: por prefixo (até 500 termos,
  que o DeCS devolve em ordem alfabética do termo inteiro) e por palavra
  inteira (o DeCS põe o termo exato primeiro). Os termos são ordenados no
  plugin antes de escolher os 25 descritores a resolver.
- Mostra no máximo 15 sugestões (MAX_SUGGESTIONS em DecsKeywordsPlugin.php).
  Ordem: nome igual ao texto digitado (nunca é cortado), depois descritor com
  sinônimo igual ao texto, nomes que começam com o texto (os mais curtos
  primeiro), nomes com palavras começando por cada palavra digitada e, por
  último, os achados só por sinônimo.
- Com só 3 letras de um prefixo muito comum ("sau"), o termo mais geral pode
  ficar de fora; ele aparece ao completar a palavra ("saude").
- Enter sem opção destacada: consulta o DeCS imediatamente, sem esperar a pausa,
  e mantém o texto. Seleciona o descritor cujo nome é igual ao texto
  (ignorando maiúsculas e minúsculas) ou o único resultado retornado (sinônimo).
  Caso contrário, mostra a lista e um aviso abaixo do campo. A primeira
  opção destacada automaticamente pelo combobox não é escolhida pelo Enter;
  opção destacada com as setas ou o mouse mantém o comportamento nativo.
- Preserva seleção, remoção, idiomas e gravação nativa do OPS.
- Atua em keywords dos formulários publication\Details e publication\PKPMetadataForm.
- Não modifica arquivos centrais do OPS.

Validação e limites:
- Busca e persistência da versão anterior confirmadas na instalação do usuário.
- JavaScript verificado com node --check e teste isolado de temporizadores,
  respostas antigas, idioma, seleção, duplicados, termos livres e sinônimos.
- Busca, seleção, gravação e exibição somente do nome confirmadas no OPS pelo usuário.
- 1.2.0.0: PHP verificado com php -l e teste de integração contra a API DeCS
  (prefixos, várias palavras, acentos, sinônimos, 4 idiomas, limite, mínimo
  de 3 letras, chave inválida). 1.2.1.0: ordenação testada contra a API
  com home, homens, saude, cancer, aids, covid-19, hipertensao, diabetes mel
  e nos 4 idiomas. Cache do OPS não testado fora do OPS; se
  falhar, as sugestões continuam funcionando sem cache.
- Limitação conhecida: sair do campo com Tab ou clique fora com a lista aberta
  seleciona a sugestão destacada (comportamento nativo do combobox do OPS).
- Bloqueia termos livres nesta interface; não acrescenta validação de vocabulário
  nos endpoints de gravação contra chamadas manuais à API.
- Não remove termos antigos e não altera outras telas de edição.
- Falhas HTTP do navegador usam o tratamento nativo. Falhas PHP/DeCS retornam
  sugestões vazias e são registradas no log PHP com [decsKeywords], exceto
  chave rejeitada pelo DeCS (HTTP 401/403), que não é registrada.

Teste:
1. Digite diabetes normalmente e confira a consulta depois da pausa de 500 ms.
2. Troque rapidamente por hipertensão: resultados antigos não devem reaparecer.
3. Teste apagar o campo e alternar o idioma.
4. Selecione, remova, selecione novamente, salve e reabra.
5. Texto sem seleção não deve virar palavra-chave ao pressionar Enter.
6. Digite dengue rapidamente e pressione Enter: Dengue deve ser selecionado.
7. Digite um termo parcial e pressione Enter: o texto permanece, a lista
   aparece e o aviso "Selecione um descritor DeCS..." é exibido.
8. Pressione Enter com um descritor já selecionado: aviso de duplicado.
9. Digite febre amar e pause: Febre Amarela deve aparecer antes de completar.
10. Digite febre da dengue: Dengue deve ser sugerido (sinônimo).
11. Digite de e pause: nenhuma consulta. Pressione Enter: aviso de 3 letras.
12. Digite home e pause: Homens deve ser a primeira sugestão.
13. Digite saude e pause: Saúde deve ser a primeira sugestão.

Diagnóstico no Console:
Boolean(pkp.registry.getComponent('field-decs-keywords')) deve retornar true.
O script DecsKeywords.js precisa carregar depois de js/build.js e antes da
inicialização do formulário, conforme o padrão do plugin customQuestions.

Primeira instalação:
Configure uma única seção em config.inc.php:
[decs]
api_key = "SUA_CHAVE_DECS"
Ative Palavras-chave DeCS nos plugins genéricos do contexto.

Reversão: restaure a pasta de backup inteira e recarregue a página.

Correção final validada no OPS: sugestões mostram somente o nome; identifier
e source continuam no objeto value salvo. Busca e gravação do componente novo
foram confirmadas pelo usuário em 14/10/2026.

Ampliação para Visualizar > Metadados: busca, seleção e persistência
confirmadas pelo usuário em 14/10/2026. Mantida a versão 1.1.0.0 solicitada.
