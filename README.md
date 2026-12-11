<div align="center">

# SouhiPM

**Le backend PocketMine-MP du réseau Souhi.**

Actions joueur, permissions, transitions de monde et resynchronisation circulent entre Waterdog et PocketMine avec des paquets internes dédiés.

[![CI](https://github.com/souhiac/souhi-pm/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/souhiac/souhi-pm/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/souhiac/souhi-pm?display_name=tag&color=7c5cff)](https://github.com/souhiac/souhi-pm/releases)
[![PHP](https://img.shields.io/badge/PHP-%5E8.1-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![PocketMine API](https://img.shields.io/badge/PocketMine_API-5.51-31a8ff)](https://github.com/pmmp/PocketMine-MP)

<br>

![SouhiPM et les flux de paquets entre le client, Waterdog et PocketMine](docs/assets/architecture.svg)

</div>

## Rôle du plugin

SouhiPM s’installe sur chaque backend PocketMine. Il reçoit les paquets internes que le proxy Souhi a validés, puis laisse PocketMine exécuter le comportement de jeu avec son état faisant autorité : inventaire, entités, monde et permissions.

Le proxy reste responsable du trafic client et de l’anticheat. Les paquets Souhi restent entre le proxy et PocketMine : le proxy les consomme au lieu de les transmettre au client, et refuse leur injection depuis celui-ci. Les deux côtés doivent utiliser des versions compatibles de Souhi.

## Vue d’ensemble

```mermaid
flowchart LR
    C[Client Bedrock] <-->|Paquets Bedrock natifs| W[Waterdog + Souhi]
    W -->|Action, resync, transition| P[PocketMine + SouhiPM]
    P -->|Résultats, permissions, monde| W
    W -. consomme les paquets internes .-> C
```

### Une action, le traitement natif

```mermaid
sequenceDiagram
    participant C as Client
    participant W as Waterdog + Souhi
    participant P as PocketMine + SouhiPM
    C->>W: Mouvement ou interaction Bedrock
    W->>W: Validation anticheat
    W->>P: ActionPacket typé
    P->>P: Résolution de l'entité / inventaire natif
    P-->>W: Résultat d'action et synchronisation PocketMine
    W-->>C: Paquets Bedrock natifs
```

Les attaques et interactions d’entité sont traduites en actions compactes. PocketMine résout l’entité et appelle ses méthodes normales `Player::attackEntity()` ou `Player::interactEntity()` avec l’objet tenu faisant autorité. Les actions de bloc, l’usage d’objet et son relâchement suivent aussi les handlers natifs. Les transactions contenant une prédiction d’inventaire conservent leur format Bedrock d’origine.

## Paquets internes

Les identifiants Souhi utilisent la plage libre `0x1F8–0x1FF` du pool PocketMine de 512 entrées et restent dans la limite de 10 bits du protocole Bedrock. Le proxy et le backend doivent partager ces mêmes IDs.

| Sens | Paquet | Utilité |
|---|---|---|
| Proxy → backend | `ActionPacket` | Hotbar, attaque, interaction d’entité, interaction de bloc, usage ou relâchement d’objet |
| Proxy → backend | `TeleportPacket` | Corrige la position faisant autorité sur le backend; ne téléporte pas le client |
| Proxy → backend | `PlayerResyncPacket` | Demande une resynchronisation native d’inventaire, d’attributs, d’état joueur, de blocs ou de chunks |
| Proxy → backend | `PlayerWorldReadyPacket` | Termine une transition de monde après l’acquittement du client |
| Backend → proxy | `PermissionPacket` | Ajoute, met à jour ou retire des permissions joueur |
| Backend → proxy | `PlayerChangeWorldPacket` | Annonce le monde et l’identifiant de transition |
| Backend → proxy | `PlayerPositionAckPacket` | Publie une position observée avec le tick d’entrée associé |
| Backend → proxy | `PlayerActionResultsPacket` | Renvoie des résultats d’action ordonnés et groupés |
| Backend ↔ proxy | `PlayerWorldReadyPacket` | Requête de disponibilité et confirmation de la transition active |

`ActionPacket` regroupe six types de payload dans un seul paquet. Chaque action porte un identifiant monotone et l’identifiant de transition du monde. Les résultats distinguent `APPLIED`, `REJECTED`, `STALE` et `PROCESSED`; ce dernier indique qu’un handler a traité l’action, pas nécessairement que le jeu l’a acceptée.

## Transitions de monde et resynchronisation

```mermaid
stateDiagram-v2
    [*] --> Stable
    Stable --> Transition: PlayerChangeWorldPacket
    Transition --> Waiting: chunks destination envoyés
    Waiting --> Stable: PlayerWorldReady confirmé
    Transition --> Disconnected: délai backend dépassé
    Waiting --> Disconnected: délai backend dépassé
    state "Attente du client" as Waiting
    state "Déconnexion" as Disconnected
```

Une transition possède un identifiant d’époque. Les actions et acquittements d’une ancienne époque deviennent périmés et ne peuvent pas terminer la transition courante. Pendant le changement, PocketMine applique une barrière temporaire aux mouvements et restaure le réglage de prédiction qu’il avait trouvé auparavant.

Les demandes de resynchronisation sont bornées : au plus 16 positions de bloc et 4 colonnes de chunk par paquet. Le backend limite aussi la distance des cibles et ne génère pas de chunk pour répondre à une demande. La publication des résultats d’action est regroupée jusqu’à 128 résultats par paquet.

## Installation et développement

Le PHAR est nommé **`souhi-pm.phar`**. Installe la même version sur chaque backend PocketMine et déploie la version correspondante du proxy Souhi.

```sh
composer install
composer build
```

Le fichier généré se trouve dans `build/souhi-pm.phar`. Les contrôles disponibles :

```sh
composer csfixer-check
composer analyze
composer qa
```

Pour appliquer le formatage avant une modification : `composer csfixer`.

Les fixtures de codec et de logique backend se lancent avec l’autoloader de Composer ou celui du PHAR :

```sh
php tests/packet-pool.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
php tests/backend-actions.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
php tests/player-resync-codec.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
```

Voir [`docs/BUILD.md`](docs/BUILD.md) pour les workflows CI et release. La CI vérifie le style, PHPStan, les fixtures et la génération du PHAR. Un tag de release doit correspondre à `version` dans `plugin.yml`.

## Compatibilité et limites connues

- PHP `^8.1` et API PocketMine `5.51.0` (Axolotl-PM `^5.51`).
- Le proxy doit reconnaître les mêmes identifiants et formats de paquets que le backend.
- `PlayerPositionAckPacket` publie un instantané lié au dernier tick observé; PocketMine ne fournit pas ici de reçu exact prouvant qu’un mouvement client a été accepté.
- Les tests de fixtures n’émulent pas un client Bedrock complet. Les transitions visuelles, l’acquittement réel des chunks et les scénarios en direct restent à valider en jeu.
- L’API native PocketMine ne permet pas de savoir quel plugin a posé un booléen de prédiction à `true`; SouhiPM restaure la valeur précédente et respecte un plugin qui la modifie explicitement pendant la transition.

## Organisation du code

```text
src/
├── packet/       Paquets, pool, codecs et actions typées
├── handler/      Dispatch et traitement backend des paquets
├── session/      État par joueur, permissions, monde et publication
└── state/        Résultats d’action et état de transition
```

---

<div align="center">

**SouhiPM** · un backend PocketMine pour le protocole interne de Souhi

</div>
