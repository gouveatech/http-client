# GT-FRAMEWORK-012-REAUDIT-001 — Reauditoria independente do HTTP Client

## Retomada

- Feito e provado: auditoria do código real; 8 defeitos corrigidos com regressão; `composer check` verde (122 testes).
- Decisões fechadas: bloqueio IPv4/IPv6 por CIDR real; framing do corpo fica sob controle do transporte; URL do cURL reconstruída de componentes validados.
- Bloqueio atual: nenhum; CI 12/12 verde no SHA corrigido.
- Próximo passo: release (tag, GitHub Release, Packagist) em missão própria, fora desta.

## Veredito

**APROVADO PARA RELEASE** no SHA corrigido `ebf019e` (CI 12/12 verde, abaixo). O candidato original (`2fe15a9`, CI 12/12 verde) **não** estava apto: a CI verde não detectava os defeitos D1–D2, pois nenhum teste cobria os intervalos de rede. Por isso o candidato anterior fica **substituído** pelo SHA desta missão.

Nenhuma tag, GitHub Release ou publicação no Packagist foi criada. Nenhuma biblioteca já homologada foi alterada.

## Achados reais e correções

| # | Defeito | Prova (antes) | Correção | Regressão |
|---|---|---|---|---|
| D1 | **SSRF, crítico.** A lista de prefixos IPv4 usava `'\x64\x40'` entre aspas simples; o PHP não interpreta `\x` nelas, então nenhum prefixo casava. Eram aceitos como públicos: 100.64.0.0/10 (inclui 100.100.100.200, metadata da Alibaba), 192.0.0.0/24, 192.0.2.0/24, 192.88.99.0/24, 198.18.0.0/15 (a máscara cobria só 198.18.x), 198.51.100.0/24, 203.0.113.0/24 e 224.0.0.0/4. | `authorize()` devolvia `ALLOWED` para todos | Lista CIDR (`IPV4_BLOCKED`) com comparação por bits (`inCidr`) | `DestinationPolicyTest` (literal e resposta DNS, mais fronteiras públicas 100.63.255.255, 100.128.0.1, 198.17.255.255, 198.20.0.1) |
| D2 | **SSRF, alto.** IPv6 dentro de 2000::/3 que embute IPv4 ou é especial passava: 6to4 `2002:7f00:1::` (127.0.0.1) e `2002:a9fe:a9fe::` (169.254.169.254), Teredo, 2001::/23, 3fff::/20 | resolver devolvendo esses AAAA era aceito | `IPV6_BLOCKED`: 2001::/23, 2001:db8::/32, 2002::/16, 3fff::/20, 5f00::/16 | idem |
| D3 | IPv6 literal (`http://[::1]/`) recusado até no modo trusted, e sempre recusado na política (colchetes) | `RequestException` | `DestinationPolicy::canonicalHost()` aceita e canonicaliza literais IPv6, inclusive na allowlist | teste de allowlist canônica e de validação |
| D4 | **PSR-7:** o corpo da resposta ficava posicionado no fim; `getContents()` devolvia vazio | `tell=51 size=51 len=0` | `rewind()` antes de entregar | `testResponseBodyIsRewound...` |
| D5 | **Framing:** corpo de tamanho desconhecido com `Content-Length` saía com `Transfer-Encoding: chunked` e `Content-Length` juntos; `Transfer-Encoding` do chamador não era controlado | capturado em servidor bruto | `Transfer-Encoding` e `Content-Length` não aplicável viram `RequestException` | `testConflictingBodyFramingIsRejected` |
| D6 | POST/PUT/PATCH vazio sem `Content-Length: 0`; header de valor vazio descartado pelo cURL; `Expect: 100-continue` implícito | capturado | `Content-Length: 0`, `Nome;`, `Expect:` | testes de headers e de upload sem tamanho (sem espera de 1 s) |
| D7 | `Retry-After` maior que o prazo restante dormia até o fim e descartava uma resposta válida, terminando em `NetworkException` | leitura do fluxo | devolve a resposta recebida (ou a exceção original, para falha de rede) | `testRetryAfterLongerThanTheTotalTimeout...` |
| D8 | Endurecimento: `CURLOPT_URL` vinha de `(string)$uri`, abrindo diferencial entre o parser do PSR-7 e o do cURL; nomes de header não eram validados | revisão | URL reconstruída de scheme, host e porta validados (caminho vai em `REQUEST_TARGET`); nome de header validado | `testInvalidHeaderNames...AndThrowingBodies...` |

## Segurança SSRF (resultado)

- **Cadeia URI → validação → DNS → classificação → cURL:** o endereço classificado é o mesmo fixado por `CURLOPT_RESOLVE`; handle novo por salto, com `FRESH_CONNECT` e `FORBID_REUSE`. Não há diferença entre IP validado e IP usado.
- **DNS rebinding e mudança entre tentativas:** cada tentativa e cada salto refazem resolver, validar e fixar. Respostas mistas são recusadas por inteiro. Falha ou resposta vazia do resolver vira erro de rede, sem conexão.
- **Notações alternativas:** `127.1`, `2130706433`, `0x7f.1`, `0177.0.0.1`, trailing dot, espaço e tab são recusados; IPv4-mapped e NAT64 são recusados (fail-closed).
- **Proxy do ambiente:** `CURLOPT_PROXY ''` e `NOPROXY '*'`. **Redirects do cURL:** desligados; o cliente refaz o salto manualmente com revalidação.
- **Userinfo, fragmento, esquema e porta:** recusados ou restritos por allowlist.
- **Contratos dos modos:** o restrito (`DestinationPolicy`) classifica todo salto; o trusted não classifica nenhum e agora está explícito no README e no THREAT-MODEL, incluindo seguir redirects.

## Redirects, credenciais e retries (resultado)

Sem defeito além dos listados. Confirmado por leitura e testes existentes: limite de saltos (máx. 10), ciclos limitados pelo teto e retornados como 3xx, 301/302 POST e 303 para GET, 307/308 sem replay entre origens, remoção de tudo exceto quatro headers de negociação entre origens (também em downgrade de esquema), 3xx devolvido como resposta quando redirect está desligado ou recusado, retry desligado por padrão, métodos não idempotentes só com opt-in, corpo não seekable não é repetido, prazo total compartilhado entre tentativas e saltos.

## Compatibilidade PSR

- PSR-18: respostas 3xx, 4xx e 5xx não viram exceção; `RequestException` e `NetworkException` implementam as interfaces PSR-18 e preservam o request original.
- PSR-7 1.1/2.x e PSR-17: o pacote só usa as interfaces e as factories injetadas; mensagens não são mutadas (todas as alterações usam `with*`). Job dedicado de PSR-7 1.1 na CI.
- Streams: corpo binário, não seekable, de tamanho desconhecido e que lança exceção na leitura são cobertos.

## Verificações locais (PHP 8.5.13, cURL 8.23.0)

- `composer validate --strict`, PHP lint, PHPStan máximo sem baseline e `composer audit --locked`: limpos.
- PHPUnit: **122 testes, 198 asserções** (eram 21 e 66).
- Code Audit `scan --changed`: zero achados.
- Benchmark local reproduzível, só em loopback e sem alegação comparativa: política 20,9 µs por verificação (inclui agora a checagem por CIDR); transferência de 100 requisições 171,9 ms sem política e 130,3 ms com; pico de memória 2.097.152 bytes.

## SHAs e CI

- Candidato original: `2fe15a9` (funcional), `b7a8b2e` (relatório da missão 012).
- SHA funcional corrigido e aprovado: `ebf019e` (`ebf019e` em `origin/main`).
- CI do SHA corrigido: [run 50658895640](https://github.com/gouveatech/http-client/actions/runs/50658895640), 12/12 jobs verdes (PHP 8.1–8.5 em Ubuntu e Windows, PSR-7 1.1, Code Audit e Git metadata).
- Este relatório é documental; o commit que o registra não altera o SHA funcional.

## Limitações legítimas (mantidas documentadas)

- Resolver DNS do sistema é síncrono; o timeout do cURL não o interrompe. Mitigação: injetar `DnsResolverInterface` com prazo próprio.
- Em PHP anterior ao 8.5, `CURLOPT_INFILESIZE_LARGE` não existe: corpos acima de 2 GiB não anunciam tamanho; o limite de bytes continua valendo no callback.
- PSR-18 síncrono não oferece cancelamento externo.
- NAT64 exige allowlist explícita com `blockPrivateNetworks: false`; é uma restrição deliberada, fail-closed, e não um defeito.

Não ficou defeito tecnicamente corrigível aberto.
