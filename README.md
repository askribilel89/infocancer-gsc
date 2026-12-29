# InfoCancer GSC

InfoCancer GSC importe les données de performance de Google Search Console (GSC) pour suivre l’évolution du trafic issu de la recherche Google. L’application compare deux périodes, aide à identifier les pages à optimiser et peut produire une synthèse avec Gemini.

Le [guide d’utilisation PDF](documentation/InfoCancer-GSC-Documentation.pdf) est disponible dans le dossier `documentation/` de la copie de travail.

## Installer l’application en local

Prérequis pour le parcours documenté sous WampServer ou équivalent : PHP, Composer et MariaDB. Le projet déclare PHP 8.2 minimum. Utilisez PHP 8.3 ou supérieur avec les dépendances de développement, qui incluent PHPUnit 12. Activez notamment les extensions PHP `pdo_mysql`, `ctype` et `iconv`.

À la racine du projet, créez ou complétez `.env.local` avec vos paramètres. Renseignez un secret applicatif unique et le compte MariaDB prévu pour l’application. Adaptez `serverVersion` à votre installation. Encodez les caractères réservés du mot de passe dans l’URL.

```dotenv
APP_SECRET=remplacer-par-un-secret-unique
DEFAULT_URI=http://127.0.0.1:8000
DATABASE_URL="mysql://utilisateur:mot-de-passe@127.0.0.1:3306/infocancer-gsc?serverVersion=11.5.2-MariaDB&charset=utf8mb4"
DATABASE_TABLE_PREFIX=icgsc_
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0
```

Le préfixe `icgsc_` correspond aux noms des tables dans les migrations fournies. Gardez les secrets dans `.env.local`.

La procédure suppose que votre copie contient le fichier `.env` du projet et les fichiers de `migrations/`. Ces éléments sont ignorés par Git dans ce dépôt. Récupérez-les auprès du mainteneur si vous partez d’un clone qui en est dépourvu.

```sh
composer install
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate
php bin/console app:create-admin "admin@example.com" "VOTRE_MOT_DE_PASSE"
php -S 127.0.0.1:8000 -t public
```

Si le compte MariaDB ne peut pas créer la base, faites-la créer par l’administrateur de la base avant d’exécuter les migrations. Ouvrez `http://127.0.0.1:8000/login` et connectez-vous avec le compte créé par la commande Symfony. Ce compte donne accès à InfoCancer GSC. Le compte Google intervient ensuite pour autoriser l’import.

## Créer un compte Google et l’ajouter comme testeur GSC

Utilisez la **même adresse de compte Google** pour accéder à la propriété Search Console, figurer parmi les utilisateurs test de l’application OAuth et donner le consentement lors de la connexion Google.

### 1. Créer le compte Google et donner accès à la propriété

1. Si le testeur n’a pas encore de compte Google, ouvrez la page de connexion Google, choisissez **Créer un compte** et terminez l’inscription. Il peut utiliser une adresse existante ou créer une adresse Gmail. [Aide à la création d’un compte Google](https://support.google.com/accounts/answer/27441?hl=fr)
2. Dans Search Console, le propriétaire ouvre la propriété du site à analyser. Si elle manque, il choisit **Ajouter une propriété**, sélectionne **Domaine** ou **Préfixe de l’URL**, puis suit les étapes de vérification. [Ajouter une propriété à Search Console](https://support.google.com/webmasters/answer/34592?hl=fr)
3. Le propriétaire ouvre **Paramètres → Utilisateurs et autorisations → Ajouter un utilisateur**, saisit l’adresse du testeur, choisit **Accès complet** pour consulter les données de performance et valide. Le testeur ouvre ensuite Search Console avec cette adresse et vérifie qu’il peut sélectionner la propriété et consulter **Performances**. [Gérer les accès à une propriété](https://support.google.com/webmasters/answer/7687615?hl=fr)

### 2. Inscrire le compte comme utilisateur test OAuth

1. Dans Google Cloud Console, sélectionnez le projet utilisé par InfoCancer GSC ou créez-le pour la première installation. Dans **API et services → Bibliothèque**, activez **Google Search Console API** dans ce projet. [Fiche de l’API Search Console](https://console.cloud.google.com/apis/library/searchconsole.googleapis.com)
2. Dans **Google Auth Platform → Branding** (Présentation), renseignez le nom de l’application, l’e-mail d’assistance et l’adresse de contact si Google les demande. Dans **Audience**, choisissez le type **Externe** et gardez l’état de publication **Test**. [Configurer l’écran de consentement](https://developers.google.com/workspace/marketplace/configure-oauth-consent-screen)
3. Toujours dans **Audience**, ouvrez **Utilisateurs test → Ajouter des utilisateurs** et enregistrez l’adresse Google autorisée sur la propriété. [Gérer l’audience OAuth](https://support.google.com/cloud/answer/15549945?hl=fr)
4. Pour une première configuration, déclarez dans **Accès aux données** les autorisations `https://www.googleapis.com/auth/webmasters.readonly` et `https://www.googleapis.com/auth/userinfo.email`. Dans **Clients**, créez un client OAuth de type **Application Web** et ajoutez `http://127.0.0.1:8000/gsc/oauth/callback` aux **URI de redirection autorisés**. Si l’application est hébergée ailleurs, utilisez son URL réelle suivie de `/gsc/oauth/callback`. Le protocole, l’hôte, le port et le chemin doivent correspondre exactement à `GOOGLE_REDIRECT_URI`. [Configurer un client OAuth Web](https://developers.google.com/identity/oauth2/web/guides/get-google-api-clientid)

Renseignez les valeurs du client OAuth dans `.env.local` pour l’installation locale :

```dotenv
GOOGLE_CLIENT_ID=identifiant-du-client-oauth
GOOGLE_CLIENT_SECRET=secret-du-client-oauth
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/gsc/oauth/callback
```

### 3. Vérifier l’accès du testeur dans InfoCancer GSC

1. Ouvrez l’application sur la même adresse que celle utilisée pour le retour OAuth, puis connectez-vous à InfoCancer GSC.
2. Dans **Search Console** (`/gsc`), cliquez sur **Connecter Google Search Console**. Si un compte est déjà connecté, cliquez sur **Reconnecter Google**. Sélectionnez le compte du testeur et accordez les autorisations demandées.
3. Cliquez sur **Actualiser la liste** au besoin, puis sur **Activer** pour la propriété voulue. Cliquez sur **Synchroniser maintenant** et vérifiez le résultat dans **Dernières syncs**. Les données importées sont accessibles dans **Voir les pages**.

En mode externe **Test**, Google fait expirer au bout de sept jours le jeton de renouvellement utilisé pour l’accès à Search Console. Reconnectez le compte Google pour reprendre les imports après expiration. L’application utilise une connexion Google commune à l’instance. [Durée de validité des jetons OAuth](https://developers.google.com/identity/protocols/oauth2/#expiration)

## Utilisation quotidienne

| Écran | Action |
| --- | --- |
| Tableau de bord `/` | Accéder aux fonctions de l’application. |
| Search Console `/gsc` | Connecter Google, activer une propriété et importer une plage de dates. |
| Pages `/gsc/pages` | Consulter les données synchronisées. |
| Rapport `/gsc/report` | Comparer les clics, les impressions, le CTR (taux de clics) et la position moyenne. Les onglets présentent les hausses, les baisses et les opportunités. Exporter le rapport en CSV. |
| Pages suivies `/suivi` | Ajouter ou retirer des URL et ouvrir le rapport consacré à ces pages. |
| Optimisations `/optimizations` | Consigner les actions SEO et lancer un audit des signaux HTML. |
| Analyse IA `/gsc/report/ia` ou `/suivi/rapport/ia` | Générer une synthèse Gemini à partir du rapport correspondant. |

La comparaison porte par défaut sur deux périodes de 28 jours. Pour ajuster l’historique disponible, sélectionnez une plage plus large dans le formulaire de synchronisation. Les dates proposées vont de J−58 à J−3.

Pour activer l’analyse IA, renseignez `GEMINI_API_KEY` et, si nécessaire, `GEMINI_MODEL` dans `.env.local`. Les analyses et imports manuels démarrent dès le clic, sans CRON. Gardez la page ouverte pendant la requête. La commande facultative `app:gsc:sync --async` nécessite toujours un consommateur Messenger.

## Dépannage

| Symptôme | Vérification |
| --- | --- |
| Google refuse l’accès (`access_denied`) | Vérifiez que l’adresse sélectionnée figure dans les utilisateurs test du même projet que le client OAuth, puis accordez le consentement demandé. |
| Google affiche `redirect_uri_mismatch` | Comparez l’URI enregistrée dans Google Cloud à la valeur exacte de `GOOGLE_REDIRECT_URI`. |
| La propriété est absente | Vérifiez-la dans Search Console avec le compte Google connecté, puis actualisez les propriétés dans l’application. |
| La synchronisation échoue avec `invalid_grant` | Reconnectez Google depuis l’écran Search Console. En mode Test, le jeton de renouvellement peut avoir expiré. |
| Le rapport est vide | Vérifiez la propriété active, le résultat de la synchronisation, les dates et les filtres du rapport. |
| L’analyse IA reste en attente | Vérifiez les délais HTTP, les journaux PHP et la clé Gemini. Les anciennes demandes en file ne sont pas reprises automatiquement. |
