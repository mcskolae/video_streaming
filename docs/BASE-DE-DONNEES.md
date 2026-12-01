# Modèle de données

PostgreSQL 17. Le schéma ci-dessous est **vérifié par un test** (`tests/Feature/SchemaDocumentationTest.php`) : chaque table et chaque colonne du diagramme doit exister dans la base issue des migrations.

```mermaid
erDiagram
    users ||--o{ favorites : "met de côté"
    users ||--o{ watch_progress : "regarde"
    titles ||--o{ favorites : "est mis de côté"
    titles ||--o{ seasons : "contient"
    seasons ||--o{ episodes : "contient"
    titles }o--o{ genres : "title_genre"
    titles ||--o| media_assets : "film : une vidéo"
    episodes ||--o| media_assets : "épisode : une vidéo"
    media_assets ||--o{ renditions : "qualités HLS"
    media_assets ||--o{ watch_progress : "position"

    users {
        uuid id PK
        string name
        string email UK
        timestamp email_verified_at
        string password
        string role
        timestamp suspended_at
        string remember_token
        timestamp created_at
        timestamp updated_at
    }
    genres {
        uuid id PK
        int tmdb_id UK
        string name
        timestamp created_at
        timestamp updated_at
    }
    titles {
        uuid id PK
        string type
        int tmdb_id
        string slug UK
        string title
        string original_title
        text overview
        smallint release_year
        smallint runtime_minutes
        string poster_path
        string backdrop_path
        string status
        timestamp published_at
        boolean is_playable
        timestamp created_at
        timestamp updated_at
    }
    title_genre {
        uuid title_id PK
        uuid genre_id PK
        boolean is_primary
    }
    seasons {
        uuid id PK
        uuid title_id FK
        smallint number
        string name
        text overview
        timestamp created_at
        timestamp updated_at
    }
    episodes {
        uuid id PK
        uuid season_id FK
        smallint number
        string name
        text overview
        smallint runtime_minutes
        string still_path
        boolean is_playable
        timestamp created_at
        timestamp updated_at
    }
    media_assets {
        uuid id PK
        uuid title_id FK
        uuid episode_id FK
        string source_path
        string status
        int duration_seconds
        text error_message
        string hls_master_path
        timestamp created_at
        timestamp updated_at
    }
    renditions {
        uuid id PK
        uuid media_asset_id FK
        string label
        smallint width
        smallint height
        int video_bitrate_kbps
        string playlist_path
        timestamp created_at
        timestamp updated_at
    }
    favorites {
        uuid user_id PK
        uuid title_id PK
        timestamp created_at
    }
    watch_progress {
        uuid user_id PK
        uuid media_asset_id PK
        int position_seconds
        int duration_seconds
        boolean completed
        timestamp updated_at
    }
```

Les tables techniques de Laravel (`sessions`, `cache`, `jobs`, `migrations`…) ne sont pas représentées.

## Contraintes qui portent les règles métier

La base refuse un état invalide même si l'application a un défaut : les règles importantes sont des contraintes `CHECK`, `UNIQUE` ou de clé étrangère, doublées par des tests.

| Table | Contrainte | Règle |
|---|---|---|
| `titles` | `UNIQUE (type, tmdb_id)` | un film ou une série TMDB n'est importé qu'une fois |
| `titles` | `titles_published_has_date` : `(status = 'published') = (published_at IS NOT NULL)` | un titre publié a une date, un brouillon n'en a pas |
| `titles` | `titles_published_movie_playable` | un film publié est lisible |
| `titles` | `titles_series_not_flagged` | une série n'a pas de drapeau `is_playable` : elle est lisible par ses épisodes |
| `titles` | `release_year` entre 1870 et 2100, `runtime_minutes` entre 1 et 10000 | valeurs plausibles |
| `seasons` | `UNIQUE (title_id, number)` | pas deux saisons de même numéro |
| `episodes` | `UNIQUE (season_id, number)` | idem pour les épisodes |
| `media_assets` | `media_assets_target_exactly_one` : `(title_id IS NULL) <> (episode_id IS NULL)` | une vidéo illustre un film **ou** un épisode, jamais les deux, jamais aucun |
| `media_assets` | `UNIQUE (title_id)`, `UNIQUE (episode_id)` | une seule vidéo par film ou épisode |
| `media_assets` | `media_assets_ready_has_stream` | une vidéo prête a une durée et un flux |
| `media_assets` | `media_assets_failed_has_error`, `media_assets_error_only_when_failed` | seule une vidéo en échec porte un message d'erreur, et elle en porte toujours un |
| `media_assets` | `status` dans (`uploaded`, `queued`, `processing`, `ready`, `failed`) | machine d'états |
| `renditions` | `UNIQUE (media_asset_id, label)` | une qualité (720p, 1080p…) par vidéo |
| `favorites` | clé primaire `(user_id, title_id)` | un favori est unique ; l'ajout est idempotent |
| `watch_progress` | clé primaire `(user_id, media_asset_id)` | une progression par membre et par vidéo |
| `watch_progress` | `CHECK (position_seconds <= duration_seconds)` | la position ne dépasse jamais la durée |
| `users` | `users_email_lowercase`, `UNIQUE (email)` | une adresse, une seule graphie |
| `users` | `role` dans (`user`, `admin`) | rôles connus |

Les suppressions sont en cascade du parent vers ses dépendants (titre → saisons → épisodes → vidéo → qualités ; compte → favoris et progressions). Un genre utilisé ne peut pas être supprimé (`ON DELETE RESTRICT` sur `title_genre.genre_id`). Chaque titre a au plus un genre principal (`is_primary`, index unique partiel `title_genre_one_primary`) : c'est le premier genre de la liste TMDB, et il détermine la rangée où le titre apparaît sur l'accueil.
