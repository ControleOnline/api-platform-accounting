# Fluxo de status do pedido de compra (oficial)

Regra do dono, 31/12/2026. Todo pedido de compra (`orders.order_type = 'purchase'`, contexto `order`) segue:

| Ordem | Status (`status.status`) | Rótulo | `real_status` | Estoque |
|---|---|---|---|---|
| 1 | `quote` | Cotação | `pending` | não move |
| 2 | `purchase order` | Pedido de compra | `open` | não move |
| 3 | `waiting delivery` | Aguardando entrega | `open` | não move |
| 4 | `received` | Entregue | `open` | não move |
| 5 | `checked` | Conferido | `closed` | entra no estoque |

- O estoque só entra no **conferido** (`real_status = closed`), pelo `StockMovementService` do módulo de produtos.
- Cancelado (`real_status = canceled`) desfaz o que tiver entrado.
- A NF-e de compra importada da SEFAZ cria o pedido em **aguardando entrega**: o fornecedor emite a nota dias antes de a mercadoria chegar.
- Notas antigas, já recebidas e conferidas, são marcadas como conferido sem nova entrada de estoque quando o estoque já foi lançado.

## Item de NF-e que é insumo ou despesa

`POST /invoice_tax_items/{id}/confirm {"supply": true}` marca o item como `supply` (ex.: cartucho de toner): sem produto, sem linha no pedido e sem estoque. Conta como resolvido e o mesmo fornecedor + código vem marcado nas próximas notas. Item já vinculado a produto não pode virar insumo; um insumo pode ser vinculado a produto depois.
