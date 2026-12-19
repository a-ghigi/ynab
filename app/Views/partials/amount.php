<?php /** @var int $amount; ?string $currency: set for an amount in another currency; ?string $extra: raw HTML after it */ ?>
<td class="num <?= $amount < 0 ? 'neg' : 'pos' ?>"><?= milli((int) $amount) ?><?php if (! empty($currency)): ?> <?= esc($currency) ?><?php endif ?><?= $extra ?? '' ?></td>
