# Changelog

Toutes les évolutions notables de Rocket Auth. Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet respecte le [versionnage sémantique](https://semver.org/lang/fr/).

## [0.3.1] - 2026-12-18

### Modifié
- Dépôts et images sous l'organisation loussatech.

## [0.3.0] - 2026-12-17

### Modifié

- **Une nouvelle application est réservée** à la personne qui la crée, sauf avec « Ouverte à tout le monde » (`openToEveryone`). Les applications déjà déclarées ne changent pas.

## [0.2.0] - 2026-12-17

### Ajouté

- **Groupes autorisés** par client OAuth (`allowedGroups`) : seuls leurs utilisateurs peuvent se connecter à l'application, administrateurs compris. Vide, la valeur par défaut : tout le monde. Perdre l'accès ferme les connexions en cours.
- **Accès gérés depuis Rocket Console** (`/oauth/suite/access`) : groupes des applications et des utilisateurs, pour un administrateur de Rocket Auth et par le seul client qui a l'option « Peut gérer les accès ».
- **Invitations** : un lien à usage unique, valable 7 jours, avec lequel la personne choisit son mot de passe.
- `GET /oauth/suite/apps?user=` : les applications qu'une personne peut ouvrir.
- **Déconnexion back-channel** (OpenID Connect Back-Channel Logout 1.0) : les clients ont une **URL de déconnexion back-channel** (fiche du client, `backchannelLogoutUri`, 8ᵉ champ de `DEMO_OAUTH_CLIENTS`) où Rocket Auth envoie, en arrière-plan et avec nouvelles tentatives, un jeton de déconnexion signé (`iss`, `aud`, `sub`, `sid`, `events`, `iat`, `exp`, `jti`) quand l'utilisateur se déconnecte, ou qu'un administrateur désactive ou supprime son compte. Annoncée dans la découverte (`backchannel_logout_supported`, `backchannel_logout_session_supported`).
- **Sessions Rocket Auth** (`sid`) : se déconnecter révoque les jetons de rafraîchissement obtenus dans cette session et déconnecte les applications où l'utilisateur s'y est connecté ; désactiver ou supprimer un compte révoque tous ses jetons. Le jeton d'identité porte `sid`.
- `POST /oauth/suite/register` : une brique de la suite déclare elle-même son URL de déconnexion back-channel, authentifiée comme son client.
- **Appels entre briques** : les identifiants client acceptent `audience` (le client ID d'un client actif, sinon `invalid_target`) ; le jeton d'accès porte `aud` = l'application appelée, `azp` = l'appelante, et vaut 5 minutes. Les clients de démo ont le flux identifiants client.

## [0.1.0] - 2026-09-25

Première version de Rocket Auth, le fournisseur d'identité (SSO) du Middleware Rocket.

### Ajouté

- **Fournisseur OpenID Connect** :
  - découverte (`/.well-known/openid-configuration`), autorisation (`/oauth/authorize`), jetons (`/oauth/token`), `/oauth/userinfo`, clés publiques (`/oauth/jwks`), révocation (`/oauth/revoke`) et déconnexion (`/oauth/logout`, *RP-initiated logout*) ;
  - flux code d'autorisation avec PKCE (S256, obligatoire pour les clients publics), jetons de rafraîchissement renouvelés à chaque usage, identifiants client ; `prompt` (`none`, `login`, `consent`, `select_account`) et paramètre `iss` dans la réponse ;
  - jetons d'identité et d'accès signés en RS256 par une clé dédiée (`app:oidc:generate-key`, `--rotate`), distincte des sessions Rocket Auth ; durées de vie `OIDC_ACCESS_TOKEN_TTL`, `OIDC_ID_TOKEN_TTL`, `OIDC_REFRESH_TOKEN_TTL` ;
  - scopes `openid`, `profile`, `email`, `groups` (revendication `groups`) et `offline_access` ;
  - un code réutilisé ou un jeton de rafraîchissement rejoué révoque tous les jetons de l'utilisateur pour l'application ;
  - le front relaie `/oauth/…` et `/.well-known/…` : l'émetteur (`OIDC_ISSUER`) peut être l'adresse de l'interface.
- **Clients OAuth** (Administration → Clients OAuth) : confidentiels ou publics, adresses de retour et de déconnexion, scopes et flux autorisés, applications de confiance (sans écran d'autorisation), activation, secret affiché une seule fois et régénérable, date de dernière utilisation. API : `/api/oauth/clients`, `POST /api/oauth/clients/{id}/regenerate-secret`.
- **Page d'autorisation** : ce que l'application demande, compte connecté (« Ce n'est pas vous ? »), Autoriser ou Refuser ; l'accord est retenu. **Applications autorisées** : chaque utilisateur retire un accès, ce qui révoque les jetons de l'application (`GET` et `DELETE /api/consents`).
- **Page de déconnexion** : termine la session Rocket Auth et renvoie vers l'application si l'adresse est déclarée.
- **Suite Rocket** : `GET /api/suite/apps` publie les clients actifs qui ont une adresse (avec leur nom et leur icône), pour le sélecteur d'applications des briques en mode suite. Démo : Rocket Mailer, Rocket Cloud et Rocket Print déclarés comme clients (`DEMO_OAUTH_CLIENTS`), administrateurs dans le groupe `rocket-admins`.
- **Tableau de bord** : connexions aux applications et à Rocket Auth sur 30 jours, refus, sessions applicatives actives, clients OAuth, dernières connexions et activité.
- **Socle commun Rocket**, partagé avec Rocket Mailer, Rocket Cloud, Rocket Print et Rocket Doc Fusion : configuration initiale, comptes locaux, LDAP et groupes, fournisseurs OpenID Connect externes, applications externes et impersonation, tableau de bord extensible, sondes de santé, version et mises à jour (Docker, serveur sans Docker, manuelle), environnement de démo et Codespaces.
