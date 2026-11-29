<?php /** @var array $user, $pack, $errors; @var bool $eligible; @var string $reglementHtml; @var ?string $shoesPolicyImageUrl */ ?>
<h1>Crédits de jeu</h1>

<?php if ($errors !== []): ?>
    <div class="alert"><ul><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e, ENT_QUOTES) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<table class="details">
    <tr><th>Solde actuel</th><td><strong><?= htmlspecialchars(number_format((float) ($user['book_card_tickets'] ?? 0), 0, ',', ' '), ENT_QUOTES) ?></strong> crédit(s)</td></tr>
</table>

<?php if (!$eligible): ?>
    <div class="alert">
        <p>La recharge de crédits de jeu est réservée aux adhérents de la Formule Tickets.
            Pour reprendre votre adhésion, passez par le renouvellement depuis votre espace, ou contactez le club.</p>
    </div>
    <p><a class="btn" href="/espace">Retour à mon espace</a></p>
<?php else: ?>
<h2>Recharger</h2>
<table class="details">
    <tr><th><?= htmlspecialchars($pack['label'], ENT_QUOTES) ?></th>
        <td><strong><?= number_format((float) $pack['price'], 2, ',', ' ') ?> €</strong> — <?= (int) $pack['tickets'] ?> crédits ajoutés à votre solde</td></tr>
</table>

<form method="post" action="/espace/credits/checkout" class="form">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">

    <?= $this->fetch('partials/reglement_acceptance.php', ['reglementHtml' => $reglementHtml]) ?>
    <?= $this->fetch('partials/shoes_policy_acceptance.php', ['shoesPolicyImageUrl' => $shoesPolicyImageUrl]) ?>

    <button type="submit">Acheter <?= (int) $pack['tickets'] ?> crédits — <?= number_format((float) $pack['price'], 2, ',', ' ') ?> €</button>
</form>
<p class="muted">Le solde est mis à jour immédiatement après paiement. Un crédit = une séance.</p>
<?php endif; ?>
