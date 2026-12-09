# Déploiement

HomeFlix tourne en production sur une VM Oracle Cloud Always Free (ARM, Ubuntu 24.04), à l'adresse https://esgiflix.duckdns.org. Toute l'application est conteneurisée (`compose.prod.yml`).

## Architecture de production

| Service | Rôle |
|---|---|
| `nginx` | Seul service exposé (80, 443). Termine le TLS, sert les flux HLS (`/hls/`, lecture seule) et transmet le reste à `app`. |
| `app` | Laravel (PHP-FPM), utilisateur non root. |
| `worker` | Transcodage HLS avec ffmpeg (`queue:work`), une conversion à la fois. |
| `scheduler` | Tâches planifiées (purge nocturne des envois abandonnés). |
| `postgres`, `redis` | Base de données, file, cache et sessions. |
| `certbot` | Renouvellement du certificat Let's Encrypt. |

Réseaux : PostgreSQL et Redis sont sur un réseau interne, sans accès à Internet ni port publié. Seul `app` a un réseau de sortie, pour l'API TMDB. Les vidéos sont stockées sur un volume bloc monté en `/srv/media` (`MEDIA_PATH`).

## Configuration

- **Variables non secrètes** : `.env.prod`, créé depuis `.env.prod.example`, ignoré par Git.
- **Secrets** (`app_key`, `db_password`, `tmdb_api_key`) : fichiers de `secrets/` (ignoré par Git), créés par `scripts/generate-secrets.sh` et montés en Docker secrets dans `/run/secrets/`. L'application les lit avec `secret()` (`app/helpers.php`) : ils n'apparaissent ni dans le dépôt, ni dans l'environnement des conteneurs.
- **`config:cache` n'est pas utilisé** : il écrirait les secrets en clair dans `bootstrap/cache/config.php`.

## Installation sur une machine neuve

Prérequis : Docker et le plugin Compose, ports 80 et 443 ouverts (liste de sécurité Oracle et `iptables` de la VM), volume monté en `/srv/media` appartenant à l'UID 1000, nom de domaine pointant vers l'IP publique.

```sh
git clone git@github.com:mcskolae/video_streaming.git && cd video_streaming
cp .env.prod.example .env.prod        # DOMAIN, APP_URL, SENTRY_LARAVEL_DSN
scripts/generate-secrets.sh           # secrets, saisie masquée de la clé TMDB
scripts/init-letsencrypt.sh <email>   # premier certificat
scripts/deploy.sh                     # build, démarrage, migrations
docker compose -f compose.prod.yml --env-file .env.prod exec app php artisan homeflix:make-admin <email>
```

Le premier administrateur se crée en ligne de commande, mot de passe saisi de façon masquée.

## Déploiement continu

Gitflow : `main` ne reçoit que des pull requests depuis `develop`, avec la CI verte (branche protégée). Chaque push sur `main` déploie automatiquement :

1. Le job `deploy` de `.github/workflows/ci.yml` s'exécute après le job `quality`, uniquement sur `main` (jamais sur une pull request), dans l'environnement GitHub `production`.
2. Il se connecte en SSH avec une clé dédiée, restreinte côté serveur (`restrict,command="/usr/local/bin/homeflix-deploy"`) : seul le script de déploiement peut s'exécuter, sans shell ni redirection de ports.
3. `scripts/ci-entrypoint.sh` (installé en `/usr/local/bin/homeflix-deploy`, propriété de root) prend un verrou et place le dépôt sur `origin/main`.
4. `scripts/ci-deploy.sh` lance `scripts/deploy.sh`, vérifie que `/up` répond, et revient à la version précédente en cas d'échec.
5. Le workflow vérifie enfin depuis Internet que le site répond.

La copie installée du point d'entrée n'est pas mise à jour par le déploiement : après une modification de `scripts/ci-entrypoint.sh`, la réinstaller avec `sudo install -m 755 -o root -g root scripts/ci-entrypoint.sh /usr/local/bin/homeflix-deploy` sur la VM.

Secrets GitHub : `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS` (pas de confiance au premier contact). Variables : `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_URL`.

## Sécurité

- Secrets hors du dépôt et de l'environnement (voir plus haut).
- HTTPS obligatoire ; certificat Let's Encrypt (challenge HTTP), renouvelé par `certbot`, Nginx rechargé toutes les 6 heures.
- `APP_DEBUG=false`, cookies de session `Secure`, en-tête `Content-Security-Policy` avec nonce.

## Suivi des erreurs

Les exceptions non gérées sont envoyées à Sentry (`sentry/sentry-laravel`) quand `SENTRY_LARAVEL_DSN` est renseigné. Ni données personnelles (`send_default_pii` à `false`) ni valeurs des requêtes SQL ne sont transmises (`config/sentry.php`, testé dans `tests/Feature/Observability/ErrorTrackingTest.php`).

## Limites connues

- Le transcodage sur ARM, sans encodage matériel, est lent. Un worker arrêté pendant une conversion laisse la vidéo « en cours » ; elle se relance depuis `/admin/media`.
- Les flux HLS ne sont pas protégés par un compte : une URL de flux connue reste lisible.
- Pas de sauvegarde de la base : les données (comptes, catalogue TMDB) se recréent. Les migrations destructives sont protégées par une garde.
- Le port 22 doit rester joignable depuis GitHub Actions, dont les adresses changent.
