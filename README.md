# BelgainAIAgent

`BelgainAIAgent` est le domaine Laravel qui contient l’assistant IA juridique belge de Flugia.

Il collecte des sources officielles depuis Justel et Juportal, extrait le texte des pages HTML et des PDF, nettoie et structure ce texte, crée des embeddings Gemini, les stocke dans PostgreSQL avec pgvector et utilise ces données pour répondre avec un système RAG.

> Le nom `BelgainAIAgent` est conservé volontairement afin de correspondre au nom demandé pour le dossier et le namespace.

## 1. Objectif

L’assistant doit :

- répondre uniquement aux questions de droit belge couvertes par les sources enregistrées ;
- utiliser Justel pour la législation et Juportal/PDF pour la jurisprudence ;
- citer les sources utilisées et ne jamais inventer une règle ou une décision ;
- comprendre des fautes simples comme `contat de travail` ;
- réutiliser la conversation pour expliquer, résumer ou traduire ;
- importer en arrière-plan une source manquante ;
- donner une orientation provisoire pendant l’import ;
- produire ensuite une réponse finale basée sur la source officielle.

## 2. Définitions

### Justel

Source des textes de législation belge : lois, codes et articles. Une loi est stockée une fois, puis ses articles sont enregistrés séparément pour retrouver précisément les dispositions pertinentes.

### Juportal

Source de jurisprudence belge : arrêts, jugements et décisions judiciaires. Une décision est identifiée par son numéro ECLI quand il est disponible.

### PDF

Le module télécharge le PDF officiel Juportal en mémoire, en extrait le texte avec `smalot/pdfparser`, puis le découpe en passages recherchables. Il ne conserve pas de copie locale permanente du PDF.

### Scraping

Récupération contrôlée d’une page HTML ou d’un PDF officiel. Le module utilise le client HTTP Laravel avec des timeouts, des tentatives limitées, un User-Agent identifiable et des délais entre téléchargements.

### Nettoyage

Le texte Justel contient des marqueurs éditoriaux, notes, versions et séparateurs. Le nettoyage retire ce bruit avant l’embedding et avant l’envoi à Gemini, tout en gardant la règle juridique.

### Chunk

Passage d’une décision Juportal. Une longue décision est découpée en blocs d’environ 3 500 caractères pour permettre une recherche précise.

### Embedding

Représentation numérique du sens d’un texte. Le module utilise `gemini-embedding-001` avec 768 dimensions :

- chaque article Justel recherchable reçoit un embedding ;
- chaque chunk Juportal recherchable reçoit un embedding ;
- chaque question reçoit temporairement un embedding pendant la recherche ;
- pgvector compare la question aux sources enregistrées.

L’embedding de la question n’est pas enregistré comme une loi.

### pgvector

Extension PostgreSQL permettant de stocker des colonnes `vector(768)` et de calculer leur proximité. Des index HNSW accélèrent la recherche.

### RAG

Retrieval-Augmented Generation :

1. analyser la question ;
2. créer son embedding ;
3. retrouver les sources proches dans PostgreSQL ;
4. vérifier le seuil de pertinence ;
5. envoyer uniquement ces sources à Gemini ;
6. générer une réponse claire et sourcée.

### `is_active`

- `true` : l’article n’est pas identifié comme entièrement abrogé ;
- `false` : l’article est identifié comme abrogé.

Un article abrogé reste en base pour la traçabilité historique, mais le RAG standard actuel ne l’embedde pas et ne l’utilise pas pour répondre sur le droit applicable.

### `is_searchable`

- `true` : le contenu est utile pour la recherche et peut être embeddé ;
- `false` : contenu vide, placeholder `(...)`, article abrogé ou texte sans règle exploitable.

Un article peut donc avoir `is_active=true` et `is_searchable=false`.

### `embedding = null`

Le contenu n’a pas encore d’embedding. Il peut être non actif, non recherchable, en attente d’un prochain lot, bloqué par le quota Gemini ou en erreur. Une nouvelle exécution reprend les lignes encore à `null`.

## 3. Organisation du code

```text
app/Domain/BelgainAIAgent/
├── Config/                 Configuration du domaine
├── Console/Commands/       Commandes de collecte et d’embedding
├── Database/Migrations/    Tables et colonnes vectorielles
├── Exceptions/             Exceptions d’import
├── Http/Controllers/       Endpoints API
├── Http/Requests/          Validation des requêtes
├── Jobs/                   Imports asynchrones
├── Models/                 Modèles Eloquent
├── Services/               Scraping, parsing, nettoyage, RAG et Gemini
├── routes/api.php          Routes authentifiées
└── BelgainAIAgentServiceProvider.php
```

Le provider charge la configuration, la migration, les routes et les commandes du domaine. Il est enregistré dans `bootstrap/providers.php`.

## 4. Tables PostgreSQL

### `belgian_laws`

| Champ | Utilité |
|---|---|
| `id` | Identifiant interne de la loi |
| `eli_identifier` | Identifiant ELI officiel unique, par exemple `1978070303` |
| `title` | Titre officiel |
| `source_url` | URL officielle Justel |

### `belgian_law_articles`

| Champ | Utilité |
|---|---|
| `id` | Identifiant de l’article |
| `law_id` | Loi parente |
| `article_number` | Numéro comme `24`, `11ter` ou `31/1` |
| `content` | Contenu juridique |
| `is_active` | Article considéré actif ou abrogé |
| `is_searchable` | Contenu exploitable ou non par le RAG |
| `embedding` | Vecteur Gemini de 768 dimensions ou `null` |

### `belgian_justel_sources`

Inventaire relançable des URL Justel.

| Champ | Utilité |
|---|---|
| `id` | Identifiant interne |
| `eli_identifier` | Identifiant ELI découvert |
| `source_url` | URL à importer |
| `title` | Titre découvert |
| `status` | `pending`, `imported`, `failed` ou `skipped` |
| `attempts` | Nombre de tentatives |
| `last_error` | Dernière erreur |
| `created_at`, `updated_at` | Suivi temporel |

### `belgian_court_cases`

| Champ | Utilité |
|---|---|
| `id` | Identifiant de la décision |
| `ecli` | Identifiant européen unique |
| `court` | Cour ou tribunal |
| `decision_date` | Date de la décision |
| `role_number` | Numéro de rôle |
| `language` | Langue |
| `title` | Titre |
| `summary` | Résumé ou fiche Juportal |
| `source_url` | Page officielle Juportal |
| `pdf_url` | URL du PDF officiel |
| `content` | Texte complet extrait |
| `created_at`, `updated_at` | Suivi temporel |

### `belgian_case_chunks`

| Champ | Utilité |
|---|---|
| `id` | Identifiant du passage |
| `case_id` | Décision parente |
| `content` | Passage extrait |
| `embedding` | Vecteur Gemini ou `null` |
| `is_active` | Passage actif ou désactivé |
| `is_searchable` | Passage inclus ou exclu de la recherche |

### `belgian_ai_messages`

Historique minimal pour comprendre « explique davantage » ou « traduis cela ».

| Champ | Utilité |
|---|---|
| `id` | Identifiant du message |
| `session_id` | Identifiant de conversation |
| `role` | `user` ou `assistant` |
| `content` | Message ou réponse |
| `created_at`, `updated_at` | Suivi temporel |

### Tables de suivi asynchrone

- `belgian_legal_import_requests` : imports Justel demandés par le chatbot ;
- `belgian_jurisprudence_import_requests` : imports Juportal/PDF demandés par le chatbot.

Elles gardent le message, la session, la recherche interprétée, le statut, la réponse provisoire, le résultat final et l’erreur éventuelle. Elles sont nécessaires parce que scraping et embedding peuvent durer plus longtemps qu’une requête HTTP.

## 5. Flux d’une question

```text
Message du client
        ↓
Détection de l’intention, de la langue et des fautes
        ↓
Question de droit belge ?
   ├── Non → réponse limitée au périmètre belge
   └── Oui
        ↓
Nouvelle recherche nécessaire ?
   ├── Non → réutilisation de l’historique
   └── Oui
        ↓
Législation ou jurisprudence ?
   ├── Législation → articles Justel
   └── Jurisprudence → chunks Juportal/PDF
        ↓
Sources suffisamment pertinentes ?
   ├── Oui → réponse finale immédiate et sourcée
   └── Non → réponse provisoire + job asynchrone
                                      ↓
                         scraping → nettoyage → stockage
                                      ↓
                         chunking PDF → embeddings
                                      ↓
                         réponse finale via status_url
```

Seuils par défaut :

- Justel : `0.65` ;
- Juportal : `0.68` ;
- contexte provisoire : `0.50`.

## 6. Installation initiale

### Prérequis

- PHP compatible avec le projet ;
- PostgreSQL 15 avec pgvector ;
- Redis et Horizon ;
- clé Gemini API ;
- accès HTTP à Justel, Juportal et Gemini.

Le `docker-compose.yml` utilise `pgvector/pgvector:pg15`.

Créer l’environnement :

```bash
cp .env.example .env
php artisan key:generate
```

Variables minimales :

```dotenv
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=ai_service
DB_USERNAME=ai_user
DB_PASSWORD=ai_password

QUEUE_CONNECTION=redis
GEMINI_API_KEY=VOTRE_CLE
GEMINI_EMBEDDING_MODEL=gemini-embedding-001
GEMINI_EMBEDDING_DIMENSIONS=768
GEMINI_GENERATION_MODEL=gemini-2.5-flash-lite
```

Ne jamais commiter la clé Gemini.

Démarrer les services et créer les tables :

```bash
docker compose up -d --build
php artisan migrate
```

La migration active pgvector, crée les colonnes `vector(768)` et les index HNSW.

Démarrer les jobs :

```bash
php artisan horizon
```

En développement, cette commande démarre aussi le serveur et écoute les files nécessaires :

```bash
composer run dev
```

Worker manuel sans Horizon :

```bash
php artisan queue:work redis --queue=legal-imports,juportal-imports,default --tries=48 --timeout=900
```

## 7. Toutes les commandes

Afficher l’aide exacte :

```bash
php artisan help legal:collect-all
php artisan help legal:collect
php artisan help law:embed-articles
php artisan help law:audit-articles
php artisan help law:import-employment
php artisan help juportal:import
```

### Commande unique Justel + Juportal + PDF + embeddings

```bash
php artisan legal:collect-all
```

Par défaut, elle importe jusqu’à 20 lois Justel, cherche jusqu’à 5 décisions Juportal pour `contrat de travail`, extrait les PDF, crée les chunks et embeddings, puis stocke tout dans PostgreSQL.

Première exécution avec découverte Justel :

```bash
php artisan legal:collect-all --discover --justel-limit=20 --juportal-limit=5
```

Exécutions suivantes :

```bash
php artisan legal:collect-all --justel-limit=20 --juportal-limit=5
```

Changer la recherche Juportal :

```bash
php artisan legal:collect-all --juportal-query="exception d'inexécution" --justel-limit=20 --juportal-limit=5
```

Petit lot pour un serveur limité :

```bash
php artisan legal:collect-all --justel-limit=5 --juportal-limit=2 --embedding-limit=50 --delay=2000 --embedding-delay=1000
```

Réessayer les imports Justel échoués :

```bash
php artisan legal:collect-all --retry-failed
```

Collecter sans embeddings :

```bash
php artisan legal:collect-all --no-embed
```

### Justel seulement

```bash
php artisan legal:collect
```

Si l’inventaire est vide, la découverte démarre automatiquement.

Découvrir les URL sans les importer :

```bash
php artisan legal:collect --discover-only --from-year=1970 --to-year=2026
```

Découvrir puis importer un lot :

```bash
php artisan legal:collect --discover --from-year=1970 --to-year=2026 --limit=20
```

Importer sans embedding :

```bash
php artisan legal:collect --limit=10 --no-embed
```

Importer puis embedder au maximum 100 articles :

```bash
php artisan legal:collect --limit=20 --embedding-limit=100
```

### Loi relative aux contrats de travail

Importer la loi du 3 juillet 1978, ELI `1978070303` :

```bash
php artisan law:import-employment
```

Embedder uniquement ses articles :

```bash
php artisan law:embed-articles --law=1978070303
```

### Embeddings Justel

Tous les articles actifs et recherchables encore sans embedding :

```bash
php artisan law:embed-articles
```

Limiter le lot :

```bash
php artisan law:embed-articles --limit=100 --delay=1000
```

Recréer les embeddings existants :

```bash
php artisan law:embed-articles --force
```

`--force` consomme de nouveau le quota Gemini.

### Audit des articles

Simulation sans modification :

```bash
php artisan law:audit-articles --dry-run
```

Appliquer la classification et retirer les embeddings inutiles :

```bash
php artisan law:audit-articles
```

### Décision Juportal précise

```bash
php artisan juportal:import "ECLI:BE:CASS:2008:ARR.20081204.4" --embed
```

Sans `--embed`, la décision et ses chunks sont stockés mais restent sans embedding.

## 8. Commandes à exécuter une seule fois ou régulièrement

### Une seule fois par environnement

```bash
cp .env.example .env
php artisan key:generate
docker compose up -d --build
php artisan migrate
php artisan legal:collect --discover-only
```

### Processus à laisser actif

```bash
php artisan horizon
```

### Commande à répéter par lots

```bash
php artisan legal:collect-all --justel-limit=20 --juportal-limit=5
```

La commande évite les doublons et reprend les embeddings `null` après le renouvellement du quota.

## 9. API et Postman

Les routes utilisent `auth:api`, `user.active`, `company.active` et `tenant`. Envoyer :

```http
Authorization: Bearer VOTRE_TOKEN
Accept: application/json
Content-Type: application/json
```

### Chat principal

```http
POST /api/belgian-ai-agent/chat
```

```json
{
  "session_id": "postman-test-1",
  "message": "C'est quoi un contat de travail ?",
  "language": "fr"
}
```

Le champ obligatoire est `message`. Envoyer `question` à cette route produit une erreur `422`.

Si une source est disponible, la réponse HTTP est `200` avec `status: completed`. Si elle manque, la réponse HTTP est `202` avec :

```json
{
  "data": {
    "status": "collecting",
    "answer_type": "provisional",
    "answer": "Réponse provisoire...",
    "final_answer_pending": true,
    "import_request_id": "UUID",
    "status_url": "http://.../api/belgian-ai-agent/justel/import-requests/UUID"
  }
}
```

### Recherche Justel sans chatbot

```http
POST /api/belgian-ai-agent/search
```

```json
{
  "question": "Quels sont les délais pour notifier un motif grave ?",
  "limit": 5
}
```

Ici le champ est `question`. `limit` est compris entre 1 et 10.

### Chat Juportal

```http
POST /api/belgian-ai-agent/juportal/chat
```

```json
{
  "session_id": "jurisprudence-test-1",
  "message": "Que dit la jurisprudence belge sur l'exception d'inexécution ?",
  "language": "fr"
}
```

Le chat principal détecte déjà `jurisprudence`, `arrêt`, `jugement`, `Juportal` et `ECLI:BE:`. La route Juportal sert à tester directement ce flux.

### Suivre un import

```http
GET /api/belgian-ai-agent/justel/import-requests/{UUID}
GET /api/belgian-ai-agent/juportal/import-requests/{UUID}
```

Le frontend consulte le `status_url` jusqu’à `completed`, `not_found` ou `failed`.

## 10. Statuts asynchrones

| Statut | Signification |
|---|---|
| `queued` | Le job attend Horizon |
| `locating` | Recherche de la source officielle |
| `importing` | Téléchargement et extraction |
| `embedding` | Création des embeddings |
| `waiting_for_embedding` | Quota Gemini atteint |
| `completed` | Réponse finale prête |
| `not_found` | Source fiable non trouvée |
| `failed` | Erreur technique |

## 11. Performance et sécurité

- Petits lots contrôlés par `--justel-limit` et `--juportal-limit`.
- Délais contrôlés par `--delay` et `--embedding-delay`.
- Verrou Cache empêchant deux collectes simultanées.
- Un seul processus Horizon pour `legal-imports` et `juportal-imports`.
- Timeouts adaptés aux PDF longs.
- Relance sans duplication des lois et décisions.
- Conservation des textes lorsque le quota Gemini est épuisé.
- Import limité aux domaines officiels attendus.
- Clés API uniquement dans `.env`.

Pour une collecte quotidienne, utiliser un petit lot :

```bash
php artisan legal:collect-all --justel-limit=20 --juportal-limit=5
```

Si cette commande est ajoutée au scheduler Laravel, le serveur doit exécuter `php artisan schedule:run` chaque minute.

## 12. Dépannage

### `Another legal:collect process is already running.`

Une collecte détient déjà le verrou. Vérifier les processus avant toute suppression de verrou.

### HTTP `422` et `The message field is required`

Le chat attend `message`, pas `question`, et le body doit être envoyé en JSON.

### `ECONNREFUSED 127.0.0.1:8000`

Le serveur n’est pas démarré ou le port est incorrect. Utiliser `composer run dev`, `php artisan serve` ou le port Nginx Docker.

### Toujours `collecting` ou `queued`

Démarrer Horizon :

```bash
php artisan horizon
```

ou le worker manuel :

```bash
php artisan queue:work redis --queue=legal-imports,juportal-imports,default --tries=48 --timeout=900
```

### Gemini HTTP `429`

Le quota est atteint. Les textes restent en base avec `embedding=null`. Attendre ou changer de quota, puis relancer :

```bash
php artisan law:embed-articles --limit=100
php artisan legal:collect-all
```

### Article avec contenu mais sans embedding

Il peut attendre un lot, être non recherchable, abrogé ou interrompu par le quota. Vérifier `is_active` et `is_searchable`, puis lancer audit et embedding.

### Article vide mais embeddé

Ancienne classification possible. Corriger avec :

```bash
php artisan law:audit-articles
```

### Le type PostgreSQL `vector` n’existe pas

Installer pgvector ou utiliser `pgvector/pgvector:pg15`, puis relancer la migration. Ne jamais supprimer un volume PostgreSQL existant sans sauvegarde.

## 13. Vérifications PostgreSQL

```sql
SELECT COUNT(*) FROM belgian_laws;

SELECT COUNT(*) AS total, COUNT(embedding) AS embedded
FROM belgian_law_articles;

SELECT COUNT(*)
FROM belgian_law_articles
WHERE is_active = true
  AND is_searchable = true
  AND embedding IS NULL;

SELECT COUNT(*) FROM belgian_court_cases;
SELECT COUNT(*) FROM belgian_case_chunks;

SELECT status, COUNT(*)
FROM belgian_justel_sources
GROUP BY status
ORDER BY status;
```

## 14. Limites actuelles

- La collecte Justel complète nécessite plusieurs petits lots.
- Juportal est collecté selon `--juportal-query`, pas comme un téléchargement intégral de toutes les décisions.
- La qualité dépend du nombre de sources déjà importées et embeddées.
- Les articles abrogés sont conservés mais exclus du RAG standard.
- Une réponse provisoire n’est pas une réponse juridique finale vérifiée.
- L’assistant fournit une information générale et ne remplace pas un professionnel du droit pour un dossier concret.
