# GT-FRAMEWORK-012-RELEASE-FINAL — HTTP Client PSR-18

## Retomada

- Feito e provado: `v0.1.0` indexada no Packagist; source/dist apontam para `002b2d7cdab0f52b56e2361efa18ef9fb6238980`; suíte completa e integração pública aprovadas.
- Decisões fechadas: pacote sem PSR-7 concreto obrigatório; o exemplo usa Nyholm; trust mode não classifica destinos; `blockPrivateNetworks: false` permite faixas privadas/especiais para hosts explicitamente permitidos.
- Bloqueio atual: nenhum na homologação pública.
- Próximo passo: registrar este resultado no inventário consolidado; release estável já publicada e homologada.

## Veredito

**APROVADO, PUBLICADO E HOMOLOGADO.** A versão estável pública, instalação dist, regressões e integração com Core, HTTP e Logging foram verificadas.

## Código, auditoria, tag e release

- Repositório: <https://github.com/gouveatech/http-client>
- SHA funcional aprovado pelo Claudinho: `ebf019e2121575097ee22452fbf42dd8cacc23e4`.
- Commit de release, documentação e exemplo: `002b2d7cdab0f52b56e2361efa18ef9fb6238980`.
- A comparação do SHA funcional com o commit de release contém apenas documentação, configuração de `export-ignore` e o ajuste de localização do autoloader do exemplo distribuído. As oito correções auditadas permanecem presentes; não houve alteração na implementação do transporte após a aprovação.
- Auditoria: [GT-FRAMEWORK-012-REAUDIT-001.md](GT-FRAMEWORK-012-REAUDIT-001.md), veredito aprovado para release no SHA funcional.
- Tag anotada `v0.1.0`: objeto `4c6dc6673f0d69db481292ea932b34d0346bf6a7`, apontando para o commit `002b2d7cdab0f52b56e2361efa18ef9fb6238980`.
- GitHub Release pública: <https://github.com/gouveatech/http-client/releases/tag/v0.1.0> (release ID `490275632`, estável, não draft).
- CI da preparação final: [run 50660467515](https://github.com/gouveatech/http-client/actions/runs/50660467515), 12/12 jobs verdes: PHP 8.1–8.5 em Ubuntu e Windows, PSR-7 1.1 e Code Audit/Git metadata.
- `main` local e remoto ficaram no commit `002b2d7`; árvore limpa após o push.

## Manifesto e distribuição

- O manifesto foi validado com `composer validate --strict`: PHP `>=8.1 <8.6`, `ext-curl`, MIT, PSR-18, PSR-7 1.1/2.x, PSR-17 e autoload PSR-4 corretos.
- Não há dependência runtime GouveaTech nem implementação PSR-7 concreta obrigatória. `nyholm/psr7` é exemplo/dependência de desenvolvimento, não requisito runtime.
- O `.gitattributes` foi corrigido com padrões recursivos e verificado em `git archive`. O ZIP do commit de release contém 29 arquivos de pacote; nenhum arquivo de tests, benchmarks, CI, scripts, `composer.lock` ou `docs/mission` foi incluído. Código, README, changelog, licença, threat model, integração e os dois arquivos de exemplo estão presentes.
- `examples/basic.php` agora procura o autoloader Composer do projeto consumidor. A instalação exige uma implementação PSR-7/PSR-17 concreta, por exemplo `nyholm/psr7`; isso está documentado no README, na integração e nas notas da release.
- O exemplo requer `proc_open` e `stream_socket_server`, inicia somente o servidor PHP em loopback e não envia requisições externas.

## Qualidade e consumidor do archive

- `composer check` local: validate strict, lint, PHPUnit, PHPStan máximo, Composer audit e exemplo passaram.
- PHPUnit: **122 testes, 198 asserções**, incluindo as regressões da auditoria.
- Composer audit: nenhum advisory.
- Code Audit local: zero achados. Git metadata dos commits após o SHA funcional: zero achados.
- Instalei o ZIP criado por `git archive` em um consumidor Composer temporário usando um repositório `package` local que aponta exclusivamente para esse ZIP, não para o checkout. O Composer colocou o pacote em `vendor/gouveatech/http-client`; a versão do ensaio foi `0.1.0`, referência do dist `002b2d7cdab0f52b56e2361efa18ef9fb6238980` e PSR-7 `1.1` com Nyholm `1.8.3`.
- No consumidor do archive: `composer validate --strict` válido; `composer audit --locked` sem advisories; `php vendor/gouveatech/http-client/examples/basic.php` retornou `200 synthetic loopback response`.
- Essa prova valida o conteúdo do archive e o layout do exemplo, mas **não substitui** a homologação pública Packagist.

## Packagist público

- Pacote: <https://packagist.org/packages/gouveatech/http-client>; versão estável `v0.1.0` indexada.
- O consumidor isolado foi resolvido pelo Packagist com `composer require gouveatech/http-client:^0.1.0` e `nyholm/psr7:^1.8.2`; não possui repositórios customizados, path, VCS, dev-main ou aliases. O pacote foi instalado por ZIP dist em `vendor/gouveatech/http-client`, sem checkout `.git`.
- `composer.lock` registra source e dist ambos em `002b2d7cdab0f52b56e2361efa18ef9fb6238980`, correspondente ao commit alvo da tag anotada `v0.1.0`.
- Os demais pacotes públicos da integração também vieram como versões estáveis por ZIP dist: Core `v0.1.0` (source/dist `e03116a64232126ba6fedffca6709a9e9142c47c`), HTTP `v0.1.0` (source/dist `caa27f3def185970f5f816efff54e8eaab0c6091`) e Logging `v0.1.0` (source/dist `3fecedcaaf962095b7042e314e22dc6288011f14`).

## Homologação pública e integração

- No consumidor Packagist-only: `composer validate --strict` passou e `composer audit --locked` não encontrou advisories. As dependências GouveaTech foram estáveis; Nyholm PSR-7 foi `1.8.2` e as interfaces PSR resolveram em versões estáveis.
- A suíte PHPUnit completa foi executada com o runtime HTTP Client carregado do ZIP instalado em `vendor`: **122 testes, 198 asserções**, sem falhas. O harness de testes foi copiado para o projeto temporário; o pacote testado permaneceu o dist público.
- `php vendor/gouveatech/http-client/examples/basic.php` retornou `200 synthetic loopback response` no layout real de consumidor Composer.
- A integração Core + HTTP + HTTP Client + Logging passou em servidor sintético de loopback. Core resolveu `Psr\Http\Client\ClientInterface` com lifetime scoped; o HTTP kernel roteou dois work units; cada um fez transporte PSR-18 usando o cliente instalado publicamente. O observer publicou ao Logging somente os campos sanitizados de `TransferResult`.
- Os dois work units usaram tenants, correlações, credenciais e marcadores de caminho distintos. O servidor controlado recebeu os valores próprios de cada execução, foram resolvidas instâncias scoped distintas e os registros não continham tokens, caminhos nem query strings; tenant e correlação permaneceram associados ao log da execução correta.
- CI da versão publicada permanece [run 50660467515](https://github.com/gouveatech/http-client/actions/runs/50660467515), 12/12 jobs verdes para PHP 8.1–8.5 em Ubuntu e Windows, PSR-7 1.1 e Code Audit/Git metadata.
- Nenhum defeito novo foi identificado; não houve alteração funcional, movimentação de tag ou nova versão.

## Limitações legítimas

- Trusted mode não faz classificação SSRF, inclusive em redirects. Para URLs não confiáveis, usar `DestinationPolicy`.
- Com `blockPrivateNetworks: false`, a allowlist exata continua exigida, mas o host permitido pode resolver para loopback, link-local, redes privadas, metadata ou outras faixas especiais. Essa opção só deve ser usada para uma integração controlada que precise desses destinos.
- O resolver DNS do sistema é síncrono; o timeout do cURL não interrompe uma chamada DNS bloqueada. Para deadline rígido, injetar resolver com limite próprio.
- Em PHP anterior ao 8.5, corpos acima de 2 GiB não têm tamanho anunciado pela opção cURL de 32 bits; os callbacks continuam aplicando o limite configurado. O cliente é síncrono e não oferece cancelamento externo.
