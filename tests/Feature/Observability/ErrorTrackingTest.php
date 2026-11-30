<?php

declare(strict_types=1);

// Le suivi des erreurs n'envoie ni l'identité des membres ni les valeurs des requêtes SQL (mots de passe, adresses).

it('does not send personal data with the errors', function () {
    expect(config('sentry.send_default_pii'))->toBeFalse();
});

it('does not record the values of SQL queries', function () {
    expect(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse();
});
