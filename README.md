# Rocket Console

**Console d'exploitation SaaS** de la suite Rocket : une instance partagée pour tous les clients, briques vendues à la carte. Catalogue (briques, options, offres, règles de prix), comptes clients et membres, abonnements avec devis, **droits** (entitlements) lus par les briques et **clés de licence** signées pour les instances auto-hébergées. Tableau de bord MRR et journal d'audit. Pas encore de paiement.

Stack : Symfony 8.1 + [rocket/core-bundle](https://github.com/loussatech/rocket-core), Nuxt 4 + layer `@rocket/core`, PostgreSQL 16.

## Démarrer

```bash
docker compose up -d --build          # front http://localhost:4200, API http://localhost:9200/api/docs
docker compose -f compose.yaml -f compose.demo.yaml up -d --build   # démo (voir demo/README.md)
```

Développement :

```bash
docker run -d --name rocket-console-db -e POSTGRES_USER=app -e POSTGRES_PASSWORD=app -e POSTGRES_DB=app -p 127.0.0.1:55440:5432 postgres:16-alpine
cd backend
printf 'DATABASE_URL="postgresql://app:app@127.0.0.1:55440/app?serverVersion=16&charset=utf8"\nMESSENGER_TRANSPORT_DSN=sync://\n' > .env.local && cp .env.local .env.test.local
php bin/console lexik:jwt:generate-keypair && php bin/console doctrine:migrations:migrate -n
DEMO_MODE=1 php bin/console app:demo:seed
php -S 127.0.0.1:9200 -t public
cd ../frontend && npm install && NUXT_PUBLIC_API_BASE=http://localhost:9200 npm run dev -- --port 4200
```

## Configuration

| Variable | Rôle |
|---|---|
| `rocket.console.signing_key` (coffre) | Clé de signature des droits et licences : `ed25519:<32 octets base64>` (EdDSA, clé publique sur `/api/licences/public-key`) ou secret ≥ 32 caractères (HS256). Vide : pas de document signé, licences en 503. |
| `ROCKET_AUTH_URL`, `ROCKET_AUTH_INTERNAL_URL`, `ROCKET_AUTH_CLIENT_ID` (`rocket-console`), `ROCKET_AUTH_CLIENT_SECRET`, `ROCKET_AUTH_ADMIN_GROUP` | Mode suite (connexion par Rocket Auth). Vide : autonome. |
| Socle | `APP_SECRET`, `DATABASE_URL`, `JWT_PASSPHRASE`, `SETUP_TOKEN`, `SECRETS_ENCRYPTION_KEY`, `LDAP_*`, `UPDATE_*` : voir rocket-core. |

## Secrets des intégrations (coffre)

Les jetons et clés des intégrations sont gardés **chiffrés en base** dans le coffre de rocket-core (Administration → **Secrets**), plus dans le `.env`. Le code les lit par `App\Secrets\IntegrationSecrets` ; l'API ne renvoie jamais leur valeur (aperçu masqué `••••1234`). Seule la clé maîtresse `ROCKET_SECRETS_KEY` (`php bin/console rocket:secrets:generate-key`) reste dans l'environnement : la sauvegarder hors de la base.

| Ancienne variable | Secret du coffre |
|---|---|
| `ROCKET_CONSOLE_SIGNING_KEY` | `rocket.console.signing_key` |

Migration d'une instance existante :

1. `php bin/console rocket:secrets:generate-key` → `ROCKET_SECRETS_KEY` dans `.env.local` (ou l'environnement du conteneur) ; `php bin/console doctrine:migrations:migrate`.
2. `php bin/console app:secrets:migrate-env --dry-run` puis `php bin/console app:secrets:migrate-env` : importe les variables ci-dessus sous leur nom de secret (idempotent, `--overwrite` pour remplacer).
3. Retirer ces variables du `.env.local` / de l'environnement. Pendant la transition, une variable encore présente sert de repli (avertissement « deprecated » dans les journaux).

## API

Voir [docs/content/3.api/2.domain.md](docs/content/3.api/2.domain.md). Pour une brique : `GET /api/entitlements/{compte}` avec `Authorization: Bearer rco_…` (application créée dans Administration → Applications).

Licence en ligne de commande : `php bin/console console:licence:issue loussahousing --claims`.

## Tests

```bash
cd backend && php bin/console lint:container && php bin/console doctrine:schema:validate && php bin/phpunit
cd frontend && npm run lint && npm run typecheck
```

## Images Docker

Publiées par la CI (workflow réutilisable `docker-images.yml` de rocket-core) **uniquement** sur tag `vX.Y.Z` et lancement manuel (Actions → CI → Run workflow) :

| Image | Contenu |
| --- | --- |
| `ghcr.io/loussatech/rocket-console-api` | API Symfony + worker (FrankenPHP Alpine, `composer --no-dev`, opcache, cible `prod` de `backend/Dockerfile`) |
| `ghcr.io/loussatech/rocket-console-front` | Front Nuxt (`.output` seul, `node:22-alpine`, utilisateur `node`, cible `prod` de `frontend/Dockerfile`) |

- Tags : `vX.Y.Z`, `X.Y.Z`, `X.Y`, `latest` (dernier tag) et `sha-<commit>` ; multi-arch `linux/amd64` + `linux/arm64` ; labels OCI (source, version, révision), SBOM et provenance.
- Sur les PR et branches : build `linux/amd64` de validation + tests de fumée, jamais poussé.
- Le dépôt est privé : les images sont **privées** (visibilité par défaut, à garder). Plan GitHub Free : 500 Mo de stockage et 1 Go/mois de transfert pour les paquets privés (au-delà : facturé ou bloqué) — supprimer les anciennes versions (`sha-…`) et ne publier que sur tag. Pour tirer les images : `docker login ghcr.io` avec un jeton `read:packages`.
- Exemple de déploiement : [`compose.prod.yaml`](compose.prod.yaml) (base, API, worker, front, labels Traefik en commentaire).
