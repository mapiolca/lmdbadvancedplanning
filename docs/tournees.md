# Tournées journalières V1

Depuis Projets, ouvrir Tournées (routes.php). Actualiser le menu par réactivation native du module existant si nécessaire. Le lundi suivant est prérempli avec huit sites fictifs, trois techniciens et des routes synthétiques autour d’Angoulême. Modifier une durée ou déplacer une ligne pour tester une séquence. Optimiser relance la recherche. Nouvelle simulation efface l’exemple en mémoire. Aucun rendez-vous, chantier, contrat ou ordre de travail enregistré. Seul le mode est mémorisé par utilisateur et entité. Aucune migration SQL.

## Entrées

LmdbRouteSourceV1::day() fournit un tableau PHP. Exemple exécutable dans class/routedemo.class.php. LmdbDailyRoute reçoit ce tableau et l’entité autorisée. Les références externes doivent être autorisées par la source. Le POST interne accepte uniquement des besoins manuels, avec jeton, modules actifs et lecture Projets pour un utilisateur interne.

- version 1, entity entière, source, timezone de l’instance, date ISO, depot, start et end HH:MM locaux le même jour. breaks facultatif, intervalles de pause sans chevauchement. tolerance en minutes par pas de 15, zéro strict par défaut. Pas de franchissement d’un changement d’heure.
- staff (80 maximum) avec id et name, free et busy en paires HH:MM (16 par liste). Fournir des horaires disponibles couvrant tout le trajet. user facultatif sélectionné côté Dolibarr. Les occupations Agenda et congés validés (journée entière par prudence) réduisent les plages déclarées. Lecture personnelle par défaut, lecture collective conditionnée aux permissions Agenda, utilisateurs et congés si actifs. Aucun effectif chantier converti en disponibilité.
- jobs (32 maximum) avec id unique commençant par une lettre, D réservé au dépôt, name, place (nom par défaut), origin et need (manual et id par défaut) uniques ensemble dans l’entité. due ISO facultative, status urgent, due par défaut, upcoming fourni par la source sans nouveau délai, ou ineligible. isolated booléen facultatif. windows en paires locales, lock heure de début exacte facultative.
- duration totale positive en minutes, confidence facultative. Sinon chaque prestation de services (24 maximum) doit fournir minutes pour simuler un ordonnancement parallèle sur le maximum des effectifs staff (1 par défaut), avec prep commune une seule fois. Aucun apprentissage. weather par prestation parmi forecast, indoor, safe, risk, blocked ou unknown par défaut. Un risque bloquant interdit la visite. Inconnu interdit de conclure sur la sécurité.
- amount facultatif en devise de l’entité, zéro valable. included exclut un montant déjà couvert. Un même package est compté une seule fois. Valeurs contradictoires ou absentes donnent un total inconnu.
- matrix[origine][destination] en minutes entières, zéro explicite admis, null ou absence interdit le segment. Cache de session une heure par utilisateur et entité, invalidé sur changement de source, date, dépôt, lieux ou valeurs. Aucun appel réseau.
- order facultatif pour réévaluation manuelle. future indexé par date avec staff, windows par site et weather par prestation. Première date admissible jusqu’au dimanche inclus, simulation indépendante d’une visite, sans déplacer un rendez-vous. Aucune suggestion sans créneau confirmé et météo connue.

## Résultat et classement

solve renvoie routes, jobs, locks, weights, attempts, limited et éventuellement failure. Chaque simulation donne stops (leave, arrive, begin, time en minutes depuis minuit), team, return, overtime, total, travel, site, pause, wait en minutes, personMinutes sur site et unused en minutes-personnes, amount, parts, score et excluded par identifiant. Motifs possibles selon les positions essayées : road ou roadReturn inconnu, window incompatible, lock impossible, end dépassée, staff insuffisant, availability discontinue, weather dangereux, duration inconnue, ineligible, priority ou empty.

Insertions depuis les verrous, huit meilleures séquences et deux plus courtes par niveau, inversions locales, plafond de 6 000 évaluations de recherche. Élagage ou plafond signalé et journalisé. Pas de garantie d’optimum. Tri par nombre d’urgences décroissant, somme des jours de retard décroissante, nombre de visites décroissant, score décroissant puis ordre des identifiants. Équipe stable par identifiant.

Sur une amplitude A incluant la tolérance, composantes sur 100 :
- 100 × (1 − trajet / A)
- moyenne de 100 / (1 + jours restants), échéance passée ramenée à zéro jour restant, date absente sans crédit
- pourcentage de sites sans risque, composante indisponible sans crédit si une météo manque.

Pondérations balanced 40/40/20, travel 70/20/10, due 20/70/10, custom via weights de trois entiers totalisant 100. Soustraire 10 × unused / (A × taille équipe). Le prix ne participe jamais au classement.

## Sources et vérifications

PowerPlantPV PR 75 (2b47c50) documente les estimations sans API consommable. Saisir une durée validée. LMDBZoning (898fbeb) propose LmdbZoningRouter::calculate par paire de coordonnées avec fournisseur distant. Pas de matrice prête à lire pour ces lieux manuels. ClimatePlant non accessible lors de l’inspection. NotifHub expose NotifHubApi::push pour les notifications ciblées facultatives.

Exécuter php test/routes.php et php test/availability.php (doublures de l’adaptateur). Dans Dolibarr vérifier les trois retours, le verrou de 10 h 15, les exclusions, la sélection Agenda et la navigation du planning. Cible PHP 7.4 du descripteur conservée, Dolibarr 20 à 25. Les tests isolés ne valident pas ces six installations.

Pour une installation locale avec base de recette, utiliser `php test/dolibarr.php ID` avec un utilisateur interne de l’entité courante autorisé à lire le planning et son calendrier. Le code de sortie 2 indique un argument ou environnement absent, 3 à 5 un prérequis utilisateur manquant et 6 à 7 un échec du scénario.

Le test local `python3 test/access.py` exécute les points d’entrée sous deux arborescences avec un environnement PHP simulé. Il vérifie les refus de droits, de jeton, d’entité et de calendrier ainsi que le calcul autorisé. Il ne valide pas les sessions ni le contrôle CSRF du serveur distant.

## Prévisions locales

Le mode forecast de chaque prestation utilise LMDB Weather (API PHP V1, droit forecast/read). Les anciens choix manuels sont conservés. Les coordonnées explicites en degrés décimaux priment. Sinon le site PROJECTADD ou, à défaut, le tiers du projet est résolu via LMDB Zoning dans l’entité courante. Une adresse modifiée ne réutilise pas les coordonnées du site précédent. Seuls les comptes autorisés peuvent déclencher le géocodage externe.

Le serveur charge les prévisions avant la recherche. Pour chaque proposition, il contrôle les heures UTC recoupant la visite entière, fin exclue. Les prestations intérieures sont exemptées. Les seuils facultatifs rain (mm sur une heure), wind et gust (km/h) déclenchent un avertissement (risk) ou une exclusion (blocked par défaut) au dépassement strict. Zéro est valide. Un orage prévu bloque la visite. Sans seuil, seul l’orage est bloquant. Une heure ou une mesure requise absente rend le critère inconnu sans masquer un danger. Le code OMM décrit la prévision, sans garantie de sécurité. Les alertes sont regroupées par prestation. Aucun déplacement automatique.

La grille demande les projets visibles par groupes de trois. Sur sept jours à partir d’aujourd’hui, le pictogramme indique le phénomène le plus marqué et la température maximale des créneaux disponibles entre 8 h et 18 h (heure du serveur). Les infobulles natives affichent les températures, précipitations, vents et rafales heure par heure. Le détail est préchargé par Ajax sans requête au survol. Les cellules sans données restent vides. Cache navigateur de 30 minutes et cache partagé LMDB Weather par entité et coordonnées. Les données proviennent de [Météo-France via Open-Meteo](https://open-meteo.com/en/docs/meteofrance-api) ou de [MET Norway](https://api.met.no/) sous [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

## Surveillance météo des tournées

Mettre à jour LMDB Weather puis réactiver Advanced Planning pour installer la table lmdbplanning_watch et enregistrer le travail natif inactif par défaut. Activer le fournisseur et le travail dans chaque entité voulue. La fréquence initiale est de 12 h. Le planificateur Dolibarr doit être exécuté par le serveur.

Sur la fiche, le créateur disposant des droits de modification et de lecture météo choisit « Surveiller la météo ». Le serveur relit le brouillon privé et ses projets. Il fige les horaires, coordonnées arrondies et seuils des prestations en prévision locale du parcours retenu (ordre manuel ou première proposition). Aucun suivi des alternatives. Sans localisation, l’inscription échoue. Une nouvelle révision suspend la surveillance jusqu’à sa relance. Relancer aussi après changement externe du site ou des disponibilités. L’arrêt retire les fenêtres et alertes de la fiche. Aucune réservation ni replanification.

À chaque passage, le travail lit par lots de 100 les prestations de l’entité dont le début est dans ]maintenant, maintenant + 168 h]. Il compare les heures UTC du créneau aux seuils du simulateur. La fiche conserve le dernier événement et le dernier contrôle. L’entrée dans les 48 h est signalée au premier passage dans cette fenêtre si un risque persiste ou si les données manquent. Un risque peut apparaître, s’aggraver ou disparaître. Une lacune ne lève jamais une alerte. La mise à jour conditionnelle par révision et horodatage évite les doublons.

Les canaux NotifHub et courriel sont désactivés par défaut. Les messages renvoient le créateur vers la visite sans données client. Un changement de prévision ne modifie aucun objet métier et ne correspond pas à une notification CRUD. CMailFile limite donc le courriel au seul créateur. Un échec de livraison est signalé dans le travail sans réémission automatique. Tester les transitions hors réseau avec php test/watch.php.

Les badges météo du comparatif détaillent les prestations de chaque proposition. La ligne affiche le phénomène prioritaire et la température maximale des heures qui recoupent la visite. Le tiret indique une température indisponible. Les infobulles utilisent la réponse Ajax du calcul sans requête supplémentaire. Les crédits sont regroupés sous les résultats.
