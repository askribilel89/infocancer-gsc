# Plan de travail — InfoCancer GSC

Reporting SEO automatisé + agent IA (données Google Search Console).

## Prérequis locaux

| Élément | Détail |
|--------|--------|
| Stack | WAMP (Apache + MySQL + PHP), Composer, Symfony CLI (recommandé) |
| URL locale typique | `http://localhost/infocancer-gsc/public` ou virtual host |
| Comptes | Projet Google Cloud (Search Console API + OAuth), clé Gemini ou OpenAI (phase 3) |
| Démarrage local | Oui — 100 % local avant tout déploiement |

L’application **démarre et se développe entièrement en local**. Aucun serveur distant n’est requis pour la v0/v1 (sauf appels API Google / IA).

---

## Phase 0 — Socle Symfony (local)

**Objectif :** projet prêt à accueillir GSC.

- [x] Créer le projet Symfony (WebApp) — Symfony 7.4 LTS
- [x] Configurer `.env` / `.env.local` (DB MySQL WAMP, `APP_SECRET`)
- [x] Créer la base `infocancer_gsc`
- [x] Auth admin simple (Security + form login)
- [x] Layout admin de base (Twig)
- [x] Messenger (transport Doctrine)

**Livrable :** app accessible en local, login admin OK.

### Accès local (Phase 0)

```bash
# Depuis C:\wampserver\www\infocancer-gsc
php -S 127.0.0.1:8000 -t public
```

- URL : http://127.0.0.1:8000/login
- Compte créé via : `php bin/console app:create-admin email@example.com "MotDePasse"`
- Compte de démo local : `admin@infocancer.local` (mot de passe défini à la création — à changer)

---

## Phase 1 — v0 : lecture GSC

**Objectif :** ingérer et consulter les données Search Console.

- [x] Projet Google Cloud + activer Search Console API *(à faire côté Google — guide dans l’UI `/gsc`)*
- [x] OAuth 2.0 (connexion compte Google) — `/gsc/oauth/connect`
- [x] Sélection / enregistrement de la propriété GSC
- [x] Sync Search Analytics : dimensions date/page/device, métriques clics, impressions, CTR, position
- [x] Entités Doctrine : `GscConnection`, `GscProperty`, `GscSyncRun`, `GscPageMetric`
- [x] Job async de sync (Messenger) + sync immédiate + `app:gsc:sync`
- [x] UI : liste des pages, filtres (période, device, préfixe URL)
- [x] Afficher le décalage de données GSC (~2–3 jours)

**Livrable :** “Je vois les perfs GSC du site en local, filtrables.”

### Configuration Google (obligatoire pour brancher les vraies données)

1. [Google Cloud Console](https://console.cloud.google.com/) → créer un projet
2. Activer **Google Search Console API**
3. Identifiants → **OAuth 2.0 Client ID** (application Web)
4. URI de redirection : `http://127.0.0.1:8000/gsc/oauth/callback`
5. Dans `.env.local` :

```env
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/gsc/oauth/callback
```

6. Ouvrir http://127.0.0.1:8000/gsc → **Connecter Google** → activer une propriété → **Synchroniser maintenant**
7. Consulter http://127.0.0.1:8000/gsc/pages

Sync CLI :

```bash
php bin/console app:gsc:sync
php bin/console app:gsc:sync --async
php bin/console messenger:consume async -vv
```

---

## Phase 2 — v1 brief client : comparaison + reporting auto

**Objectif :** automatiser l’analyse comparative (ex. 28j vs 28j).

- [x] Sélecteur de période comparative (N jours vs N précédents) — `/gsc/report`
- [x] Calcul déterministe des deltas : Δ clics, Δ impressions, Δ CTR, Δ position
- [x] Vues métier :
  - Pages en hausse / en baisse (winners / losers)
  - Opportunités (impressions ≥ 200 + CTR &lt; 3 % ou position 8–20)
  - Pages à consolider (position ≤ 5, stables)
- [x] Génération d’un rapport structuré (page HTML + résumé CLI `app:gsc:report`)
- [ ] Planification automatique Windows Task Scheduler *(optionnel — commande prête)*
- [x] Export CSV (`/gsc/report/csv`)

**Livrable :** rapport comparatif automatisé sans IA — déjà utile pour le client.

Ouvrir : http://127.0.0.1:8000/gsc/report

---

## Phase 3 — Agent IA

**Objectif :** intégrer l’agent IA sur les résultats déjà calculés.

- [x] Interface `AiAdvisorInterface` + implémentation Gemini **ou** OpenAI *(Gemini)*
- [x] Prompt : agrégats + top N URLs scorées + consignes InfoCancer
- [x] Sortie structurée : synthèse + priorités + plan d’action
- [x] Stockage `AiReport` (date, période, contenu, modèle utilisé)
- [x] UI : “Générer l’analyse IA” sur un rapport comparatif
- [ ] (Option) envoi email du rapport

**Livrable :** reporting automatisé **avec** agent IA — conforme à l’objectif client.

Config (`.env.local`) :

```env
GEMINI_API_KEY=...
GEMINI_MODEL=gemini-3.5-flash
```

CLI : `php bin/console app:gsc:ai-report --days=28`

---

## Phase 4 — v2+ (leviers SEO avancés)

**Objectif :** leviers SEO et freins structurels.

- [x] Table `optimization_action` (URL, type, date, notes, section, score)
- [x] Couverture FAQ / Title-Meta / maillage (audit HTML léger + journal d’actions)
- [x] Stats globales des freins récurrents (`/optimizations`)
- [x] Corrélation actions passées ↔ gains GSC (avant/après, retard J+3)
- [x] Multi-filtres avancés (section site, template URL) sur `/gsc/report`
- [x] Scoring d’impact déterministe (priorisation)

**Livrable :** plan d’action stratégique corrélé à l’historique.

UI : http://127.0.0.1:8000/optimizations

---

## Ordre recommandé (résumé)

```
Phase 0 (socle)
    → Phase 1 (GSC v0)
        → Phase 2 (comparaison + reporting auto)  ← brief client “reporting”
            → Phase 3 (agent IA)                  ← brief client “agent IA”
                → Phase 4 (leviers SEO avancés)
```

## Décisions figées (ne pas rediscuter sans besoin)

1. Source = **GSC API**, pas Looker Studio comme moteur.
2. Scoring / deltas en **code** ; IA = **rédaction & priorisation**.
3. Stack = **Symfony + MySQL (WAMP)** en local.
4. Une seule IA au départ, derrière une interface interchangeable.

## Prochaine action concrète

Phases 0–4 livrées. Tester `/optimizations` (audit + actions + corrélation) et filtres section/template sur `/gsc/report`.
