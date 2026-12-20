# GT-FRAMEWORK-012 — HTTP Client PSR-18

## Retomada

- Feito e provado: cliente PSR-18 síncrono, transporte cURL, política SSRF restrita, limites e regressões locais.
- Decisões fechadas: dependências PSR explícitas, TLS verificado, redirects e retries desativados por padrão.
- Bloqueio atual: nenhum para auditoria; tag, release GitHub e Packagist permanecem fora desta missão.
- Próximo passo: auditoria independente do candidato.

## Veredito

**CANDIDATO PRONTO PARA AUDITORIA INDEPENDENTE.** Não foi criada tag, GitHub Release ou publicação no Packagist.

- Repositório: <https://github.com/gouveatech/http-client>
- Branch: `main`
- SHA funcional aprovado localmente e verificado pela CI: `2fe15a9a5485caad5b6b112812d70b96d37c3264`
- CI final: [run 50657451495](https://github.com/gouveatech/http-client/actions/runs/50657451495), 12/12 jobs verdes.
- O relatório é documental; não altera o SHA funcional acima.

## Arquitetura e contratos

- `CurlClient` implementa `Psr\Http\Client\ClientInterface`; recebe requests PSR-7 e devolve responses PSR-7.
- Response, stream e URI são produzidos por factories PSR-17 injetadas. O pacote não fornece uma implementação PSR-7 concreta.
- Compatibilidade declarada com `psr/http-message` 1.1 e 2.x; dependências PSR oficiais. Não há dependência runtime de Core, Logging, Webhook ou outro pacote GouveaTech.
- Runtime: PHP `>=8.1 <8.6`, `ext-curl`, licença MIT.
- O cliente é síncrono. Estado de transferência, handles cURL e callbacks são locais à chamada; não há estado global de request.
- Status HTTP 3xx, 4xx e 5xx são responses normais. Requests inválidos geram exceção PSR-18 de request; falhas de conexão, timeout, TLS e transferência geram exceção de rede.
- Métodos HTTP válidos, request targets origin-form e `OPTIONS *`, bodies binários e callbacks de stream são suportados. Proxy absolute-form e CONNECT authority-form são recusados.

## Segurança e políticas

- Verificação TLS de peer e hostname fica sempre ativa. CA file e CA directory são configuráveis; não há opção silenciosa para desativar validação TLS.
- O cliente de confiança aceita somente URLs HTTP/HTTPS configuradas pela aplicação e não segue redirects por padrão. URLs não confiáveis devem usar `DestinationPolicy`.
- A política restrita limita esquemas, hosts exatos e portas; bloqueia redes privadas e especiais por padrão. Todos os endereços DNS retornados são avaliados, respostas mistas são recusadas e o endereço aprovado é fixado na conexão cURL.
- Cada redirect permitido é validado antes da conexão. Em redirects cross-origin, Authorization, cookies e headers customizados são removidos. Redirects recusados retornam a response 3xx recebida.
- Timeout total e de conexão, limite de request (8 MiB por padrão), response (16 MiB), headers (64 KiB e 256 linhas) e abortos por callbacks limitam transferências.
- Retry é opt-in. O padrão permite repetição apenas dos métodos seguros/idempotentes configurados; métodos não idempotentes exigem opção explícita. Corpos repetidos precisam ser seekable. `Retry-After`, backoff, jitter e sleeper são controláveis/injetáveis.
- `TransferObserverInterface` recebe somente método, host, tentativa, status, duração, bytes e resultado; não recebe URI completa, headers, corpo ou exceção.
- Mensagens de exceção são sanitizadas. A interface PSR-18 também expõe o request por `getRequest()`; consumidores não devem registrar esse objeto integralmente, pois pode carregar credenciais.

## Correções de compatibilidade

A CI inicial revelou que `CURLOPT_INFILESIZE_LARGE` só é exposta pelo PHP a partir do PHP 8.5. O cliente agora detecta essa opção no grupo de constantes cURL; PHP 8.1–8.4 usa `CURLOPT_INFILESIZE` para tamanhos de até 2 GiB. Para corpos maiores nas versões anteriores ao PHP 8.5, não informa um tamanho cURL que possa truncar em `long` de 32 bits; o callback continua aplicando o limite configurado.

O job de compatibilidade PSR-7 também foi corrigido: Composer pode apresentar a versão mínima normalizada como `1.1` ou `1.1.0`. O teste confirma a linha 1.x a partir de 1.1, sem depender de uma única grafia.

## Verificações

`composer check` local passou após as correções:

- `composer validate --strict`: válido.
- PHP lint: passou.
- PHPUnit: 21 testes, 66 asserções.
- PHPStan máximo, sem baseline: sem erros.
- `composer audit --locked`: nenhum advisory.
- Exemplo funcional: `200 synthetic loopback response`.
- Code Audit `scan --changed`: zero achados; o job de Code Audit e Git metadata da CI também passou.
- Compatibilidade PSR-7 1.1: job dedicado verde.
- Matriz PHP 8.1, 8.2, 8.3, 8.4 e 8.5 em Ubuntu e Windows: 10/10 jobs verdes.

Os testes de integração usam servidor sintético em loopback e cobrem corpos binários, status HTTP, redirects, remoção de credenciais cross-origin, limites, timeout, retry, política de destino, falha de DNS e isolamento entre Fibers. Nenhum serviço pago ou dado de cliente foi usado.

## Benchmark reproduzível

Executado localmente com `composer benchmark`, PHP 8.5.13 e cURL 8.23.0:

- 100 transferências por cenário e 10.000 verificações de política.
- Resolução de política: 5,563 µs por verificação.
- Transferência loopback sem política: 124,175 ms/100.
- Transferência loopback com política: 112,496 ms/100.
- Pico de memória: 2.097.152 bytes.

As medições de transferência incluem somente o servidor controlado em loopback; não medem latência externa ou de produção e não sustentam alegação comparativa contra outros clientes.

## Limitações comprovadas

- O resolver de sistema é síncrono; o timeout do cURL não interrompe uma resolução DNS bloqueada. Consumidores que precisam de deadline estrito devem injetar um `DnsResolverInterface` com limite próprio.
- Em PHP anterior ao 8.5, corpos acima de 2 GiB não têm tamanho anunciado pela opção de upload de 32 bits. O callback ainda aplica o limite de bytes, mas o enquadramento de transferência depende do cURL e do protocolo negociado.
- Por ser PSR-18 síncrono, cancelamento externo de uma operação em andamento não é oferecido; timeouts e limites de transferência são os controles operacionais disponíveis.

## Referências técnicas

- [PSR-18](https://www.php-fig.org/psr/psr-18/)
- [Constantes cURL do PHP](https://www.php.net/manual/en/curl.constants.php)
- [CURLOPT_INFILESIZE_LARGE do libcurl](https://curl.se/libcurl/c/CURLOPT_INFILESIZE_LARGE.html)
