# API de Radares

API REST (JSON, somente leitura) para consultar os radares de `radar_medidor`.

## Autenticação

Envie o token do usuário no header `X-API-TOKEN` (tratado por `ApiTokenAuthenticator`).
Também funciona com sessão logada. O usuário precisa estar aprovado e ter a permissão
`PERMISSION_RADARES`. Usuários restritos por UF só enxergam as UFs permitidas.

```bash
curl -H "X-API-TOKEN: SEU_TOKEN" "https://seudominio/api/radares?uf=MG&per_page=20"
```

## Endpoints

| Método | Rota | Descrição |
|---|---|---|
| GET | `/api/radares` | Lista paginada com filtros |
| GET | `/api/radares/{id}` | Detalhe do radar, incluindo faixas |
| GET | `/api/radares/estatisticas` | Totais (aprovados, reprovados, vencidos, vencendo) |

## Filtros de `GET /api/radares`

| Parâmetro | Descrição |
|---|---|
| `uf` | Sigla da UF (ex.: `MG`). Retorna 403 se o usuário não tiver acesso. |
| `municipio` | Busca parcial (LIKE) |
| `tipo` | Tipo do medidor (igualdade) |
| `situacao` | `APROVADO`, `REPROVADO`, etc. |
| `serie` | Número de série (busca parcial) |
| `validade` | `valido`, `vencido` ou `30dias` (vence nos próximos 30 dias) |
| `bbox` | `minLng,minLat,maxLng,maxLat` (para mapas) |
| `com_coordenadas` | `1` = só radares com latitude/longitude |
| `com_waze` | `1` = só radares com link do Waze |
| `page` | Página (padrão 1) |
| `per_page` | Itens por página (padrão 50, máximo 200) |

Radares mesclados (`merged_into_id` preenchido) nunca são retornados.

## Resposta (lista)

```json
{
  "data": [
    {
      "id": 123,
      "uf": "MG",
      "municipio": "Conselheiro Lafaiete",
      "logradouro": "BR-040",
      "tipo": "FIXO",
      "marca": null,
      "modelo": null,
      "numero_serie": "ABC123",
      "situacao": "APROVADO",
      "data_ultima_verificacao": "10/03/2026",
      "data_verificacao_efetiva": "10/03/2026",
      "data_validade": "2027-03-10",
      "status_validade": "valido",
      "latitude": -20.66,
      "longitude": -43.78,
      "link_waze": null,
      "atualizado_em": "2026-12-01 10:00:00"
    }
  ],
  "meta": { "page": 1, "per_page": 50, "total": 1, "pages": 1 }
}
```

`status_validade`: `valido`, `vencendo` (até 30 dias), `vencido` ou `desconhecido`.

O detalhe (`/api/radares/{id}`) acrescenta `cep`, `nome_empresa`, `capacidade` e `faixas`.

## Erros

| Código | Motivo |
|---|---|
| 400 | `bbox` inválido |
| 401 | Token ausente ou inválido, ou usuário não aprovado |
| 403 | Sem permissão de radares ou sem acesso à UF |
| 404 | Radar não encontrado |

Observação: erros 403 lançados pelo Symfony podem vir em HTML, a menos que exista um
listener de exceções JSON para `/api/*`.
