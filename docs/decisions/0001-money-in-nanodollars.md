# 0001: Money as integer nanodollars, markup rounded up

Status: accepted · 2026-12-13

## Context

Pixelforge reports costs as exact USD strings with 9 decimals (`"0.373875000"`) and never rounds.
Its rates are USD per 1M tokens (`"12.50"`), so one token can cost a fraction of a cent.
We charge users the Pixelforge cost plus 25%. The admin report must match `GET /v1/usage`
to the last digit.

Floats can't do this: `0.1 + 0.2 != 0.3`. Cents lose the fractions.

## Decision

1. **Every amount is a `bigint` of nanodollars** ($1 = 1,000,000,000). Pixelforge's 9 decimals map
   to it exactly, so converting is lossless both ways (`Nanodollars::fromUsd` / `toUsd`).
   `fromUsd` throws rather than round if a string ever has more than 9 decimals.
2. **Maths uses `brick/math` `BigDecimal`**, never PHP floats. Rates stay decimal strings;
   `Rates::fromArray` refuses a float. The frontend formats strings it gets from the server and
   never does maths on amounts.
3. **Provider cost** = Σ tokens × rate × 1,000 nanodollars, using the `rates` saved on the generation
   (fixed by Pixelforge at creation), never today's price list. With today's rates (≤ 2 decimals) the
   result is always a whole nanodollar. If a future rate has more than 3 decimals we round the total up.
4. **User charge** = `ceil(provider_cost × 125 / 100)`. Rounding up means we never charge less
   than the 25% markup. The most it adds is 1 nanodollar ($0.000000001) per generation.
5. **One charge per generation, enforced by the database**: `credit_transactions` has a unique
   index on `(generation_id, type)`. Code bugs or races can try twice; the insert fails.
6. **Estimates use the same calculator.** The maximum (text tokens +15%, maximum reasoning) is what we
   check the balance against, so a finished generation can never cost more than the user could afford.

## Consequences

- `bigint` holds up to about $9.2 billion in nanodollars: enough.
- Report totals are integer sums, so comparing with Pixelforge's `cost_usd` is an exact equality check.
- Every new money field must be `*_nano` and `bigint`. Display goes through `Nanodollars::format`.
