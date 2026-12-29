# LMDB Advanced Planning

Module Dolibarr pour afficher et mettre à jour le planning journalier des chantiers et de leurs tâches. Il utilise les projets, tâches et temps passés Dolibarr. Il ne requiert aucun module métier supplémentaire.

## Installation

1. Copier le répertoire `lmdbadvancedplanning` sous `htdocs/custom/`.
2. Activer **Projets** puis **LMDB Advanced Planning** dans **Configuration → Modules/Applications**. L’activation crée l’extrafield entier facultatif `lmdb_required_staff` dans les tâches.
3. Ouvrir le bouton **Gantt** depuis un projet. Le module bascule automatiquement l’écran natif vers **Planning des chantiers**, également accessible depuis le menu **Projets**. La bascule conserve le projet et le mode de la vue.

## Redirection côté serveur

Pour effectuer la bascule avant le chargement de la page Dolibarr, ajouter l’une des règles ci-dessous. Appliquer la règle dans le site Dolibarr avant les règles génériques et adapter les chemins si Dolibarr est installé sous un préfixe.

Sur Apache, dans le fichier `.htaccess` à la racine du site Dolibarr, avec `mod_rewrite` activé.

```apache
RewriteEngine On
RewriteRule ^projet/ganttview\.php$ custom/lmdbadvancedplanning/planning.php [R=302,L]
```

Sur Nginx, dans le bloc `server` qui sert Dolibarr à la racine.

```nginx
location = /projet/ganttview.php {
    return 302 /custom/lmdbadvancedplanning/planning.php$is_args$args;
}
```

Pour revenir à la vue native, retirer la règle si elle est en place, puis désactiver le module. La route Gantt et le hook d’en-tête de Dolibarr 20, 22 et 23 ont été examinés pour préparer cette intégration. Le numéro de module `501730` est à vérifier dans le registre des modules propres à l’instance avant déploiement.

## Utilisation

Chaque tâche dispose de deux lignes sur une grille compacte de 28 jours. La première indique l’effectif prévu, la seconde indique les heures déjà saisies dans Dolibarr. Les en-têtes et les renseignements de la tâche restent visibles pendant le défilement. La hauteur de la grille s’adapte à la fenêtre.

La grille permet de déplacer la période, de modifier les dates de la tâche et de saisir l’effectif requis. Cet effectif s’applique du lundi au vendredi dans la période de la tâche. Une saisie dans une case « Prévu » remplace la valeur du jour, y compris le week-end. Un zéro explicite neutralise la prévision du jour. Effacer la saisie rétablit l’effectif par défaut. Les saisies journalières explicites restent rattachées à leur date quand les dates de la tâche changent.

**Enregistrer** applique le lot de modifications dans une transaction. Avant cela, les totaux se mettent à jour dans la grille. Les autres utilisateurs voient les valeurs enregistrées au prochain rafraîchissement. Les congés, la capacité disponible et les quantités « Vendu » ne sont pas calculés par cette version.

La liste des présences se rafraîchit toutes les 12 secondes et indique aussi les tâches en cours d’édition. Une présence expire après 50 secondes. Si une tâche a changé depuis son ouverture, le serveur refuse le lot sans appliquer de modification. Le brouillon reste affiché. **Recharger les tâches en conflit** abandonne les changements locaux sur ces seules tâches et laisse les autres brouillons à enregistrer.

## Tournées

[Simulation journalière, démonstration et contrat PHP V1](docs/tournees.md)

## Comparaison des chantiers

Pour une entité disposant d’un instantané de recette, le lien dans Tournées ouvre `compare.php`. La lecture exige un compte interne autorisé à lire tous les projets. L’instantané est conservé dans les documents du module pour cette entité. La page vérifie les couples projet/tâche de l’exercice et refuse les données manquantes ou rattachées à un tiers. Un survol affiche les commentaires et les valeurs journalières modifiées.

Les projets de test privés sont regroupés par libellé identique, avec une tâche par ligne annuelle. Les effectifs entiers sont des prévisions explicites. Les fractions, les croix, les chiffres réalisés, les congés, la disponibilité, les valeurs vendues et les totaux d’origine restent dans la comparaison. Une division indéfinie est représentée par un tiret. Les dates absentes ou tronquées restent sans valeur dans la tâche. Aucune durée de journée ni personne n’est déduite des chiffres. Les activités de test ont été créées sans déclencher d’envoi ou d’automatisation.

Le convertisseur local facultatif `scripts/compare.py` utilise openpyxl et les valeurs en cache du classeur. Il prend les chemins source et destination en arguments. Le fichier produit contient des données privées et doit rester hors Git. L’import de recette était ponctuel, sans point d’écriture permanent.

Pour la recette sur Develop uniquement, les valeurs positives du réalisé ont aussi été converties en pointages fictifs sur les tâches importées. La convention retenue est de 39 h sur cinq jours, soit 28 080 secondes par jour-homme. Chaque cellule est arrondie à la seconde, puis répartie entre profils de test désactivés, à concurrence d’une journée par profil et par date. Les affectations sont fictives. Les zéros, les croix et les cellules vides ne génèrent aucun temps. La grille affiche des heures décimales et la comparaison conserve les jours-hommes du fichier. Aucun calcul de durée sur site ne repose sur ces pointages.

## Intérim dans la grille

Sur un projet ouvert de l’entité active, sélectionner une case Réalisé pour voir les heures salariés, saisir un volume d’intérim collectif en heures et minutes et consulter le total. La validation est immédiate, indépendante des prévisions en cours. Un zéro retire uniquement le pointage Intérim géré par le module. La saisie préserve les autres pointages. Un conflit nécessite de rouvrir la cellule.

Un administrateur interne disposant des droits nécessaires peut créer une fois, sous la grille, le profil technique désactivé de son entité (droit de création des utilisateurs). La constante par entité LMDBADVANCEDPLANNING_AGENCY_USER conserve son identifiant. Aucun compte préexistant n’est réutilisé. Ne pas activer ce profil. Les anciennes données de test ne sont pas reclassées.

Il faut pouvoir consulter le projet, saisir du temps et modifier tous les projets pour imputer des heures à un autre utilisateur. Les restrictions de date natives restent applicables. Les pointages multiples, liés à une facture, à une intervention, à un produit ou créés hors de cette fonction sont protégés. Le module appelle les méthodes de temps de la tâche avec leurs déclencheurs natifs. Aucune table supplémentaire.
Test isolé avec doublures : `php test/agency.php`.

## Projets et Gantt

Après mise à jour, réactiver le module dans chaque entité pour enregistrer les hooks et le rôle externe PROJECTADD. Un rôle existant reste intact. La fiche projet utilise ce lien natif pour choisir un contact accessible, même chez un autre tiers. Sans contact, elle utilise le tiers du projet. Les liens multiples demandent une vérification dans Contacts/Adresses.

Les options de JPSUN sont reprises à l’activation si leur équivalent local manque. Avec la délégation JPSUN installée et les hooks réactivés, LMDB Advanced Planning est prioritaire, même pour une option à zéro. Les anciennes versions de JPSUN conservent leurs traitements actifs pour éviter les doublons. Vérifier les réglages par entité avant de désactiver JPSUN. La signature du devis propose le rattachement à un projet existant ou la création avec délai de livraison. Les commandes issues du workflow sont prises en compte. Une commande isolée ne déclenche pas la création. Les trois réglages de clôture pilotent les dates de fin et l’avancement des tâches.

Les actions de masse sur les tâches sont déléguées à JPSUN uniquement en mode historique et exclues à partir de Dolibarr 25. Tester les branches simulées avec `php test/workflows.php 24` et `php test/workflows.php 25`.

Le chevron de chaque projet et les deux commandes globales masquent ou affichent les lignes Prévu et Réalisé ensemble. Les totaux incluent toujours les lignes masquées. Le repli est conservé pendant les changements de période dans la page.

### Brouillons de tournées

Après mise à jour, recharger le module dans chaque entité pour installer les tables et menus. Dans Projets → Tournées → Nouvelle tournée, choisir la date, actualiser les projets, renseigner le dépôt et sélectionner les techniciens et projets. La liste est privée par auteur et entité. Lecture projet requise, création et enregistrement avec droit de création projet.

Pour chaque projet ouvert déjà commencé ou sans début, additionner les charges prévues des tâches non terminées divisées par leurs effectifs requis. Une charge ou un effectif manquant exclut le projet. Le seuil strict de présélection se règle par entité en heures et minutes (7 h 48 par défaut). Le calcul utilise les secondes avant arrondi à la minute supérieure pour le moteur. Les plages, trajets, pauses et disponibilités restent à vérifier séparément. La modification du seuil ne transforme pas les brouillons existants.

Le brouillon conserve les hypothèses saisies, y compris les adresses et durées initiales, avec des liens distincts vers projets et utilisateurs. Les calendriers et résultats sont recalculés. Enregistrer explicitement toute modification. Un conflit de révision impose de recharger la fiche. Aucune réservation ni intervention créée.

Les onglets Notes, Fichiers joints et Événements/Agenda utilisent les composants Dolibarr. Recharger le module pour migrer les notes et activer le contrôle documentaire par propriétaire.

### Dépôts et fiche de tournée

Dans les réglages, Dépôts permet de créer un établissement natif même sans GRH et de choisir les établissements ouverts utilisés par entité. Sans sélection, la nouvelle tournée utilise Société ou organisation. Le brouillon conserve le point de départ avec sa matrice de trajets. Les anciens départs libres restent modifiables.

Recharger le module pour initialiser le modèle tournee. Le PDF recalcule la première proposition du dernier brouillon enregistré avec les disponibilités courantes. La miniature nécessite la conversion PDF native du serveur.

Les visites sont des lignes du brouillon. Les anciennes simulations sont converties à la prochaine sauvegarde. Le rang zéro signifie hors ordre manuel. Un déplacement mémorise l’ordre de préparation sans réservation. Le crayon ouvre une seule intervention. Annuler abandonne les changements locaux. Chaque modification valide est enregistrée automatiquement. L’ouverture reste en lecture seule. En cas de conflit, la fiche signale les modifications non enregistrées. La suppression métier du brouillon emporte ses visites et liaisons.

Pour la surveillance météo facultative, voir [le guide des tournées](docs/tournees.md). Après mise à jour de Weather, réactiver le module et activer le contrôle dans Travaux planifiés.

### Validation d’une tournée

Le créateur disposant des droits de lecture et d’écriture projet peut sélectionner jusqu’à 50 tâches, demander jusqu’à trois propositions puis retenir un parcours et le valider. Seules les visites retenues doivent être réalisables. Les autres restent consultables dans À replanifier, sans réservation ni suppression de tâche. La confirmation contrôle la révision, les horaires, l’équipe, les contraintes météo et les créneaux surveillés. En cas de divergence, recharger et vérifier le parcours avant de confirmer à nouveau.

La validation est définitive. La fiche et les prochains PDF utilisent le parcours figé dans le scénario. La référence et les fichiers existants sont conservés. La météo du parcours est celle de la validation. Le suivi actif reste indépendant et ne déplace aucune visite. Aucune réservation ni synchronisation externe.

### Adresse des interventions et fiche de tournée

Avec Zoning et son géocodeur activés, les utilisateurs autorisés peuvent choisir une adresse française après quatre caractères dans Lieu. La sélection conserve la position avec la visite. Changer le lieu efface l’ancienne position et les trajets concernés. La saisie libre reste disponible. Sans assistance, les coordonnées restent facultatives.

Le PDF numérote les étapes dans l’ordre retenu. Les tracés routiers disponibles dans le cache Zoning sont continus. Les pointillés indiquent des liaisons directes, sans calcul de distance routière. Un point manquant interrompt la liaison. La carte ne charge aucune tuile. Le géocodeur configuré peut résoudre le dépôt et les sites des projets. Fond départemental simplifié hors ligne dans img/departements.json, anneaux extérieurs arrondis et bornes, IGN ADMIN EXPRESS COG 2018, Licence ouverte, via https://github.com/gregoiredavid/france-geojson.

Les maxima météo portent sur les heures recoupant la visite. Le brouillon utilise la simulation courante. Une nouvelle validation fige cette synthèse. Les validations antérieures conservent uniquement les informations enregistrées à l’époque.

Dans Trajets routiers, « Compléter les trajets avec Zoning » demande au fournisseur configuré les trajets aller et retour du dépôt et des visites enregistrées. Proposer des tournées complète aussi les durées manquantes si Zoning est disponible. Les tâches du même projet ayant exactement la même adresse et les mêmes coordonnées partagent un point. Au-delà de 11 points distincts, les lots successifs incluent chacun le dépôt. Les liaisons entre lots restent à compléter dans Trajets routiers si elles manquent. Un temps inconnu ne vaut jamais zéro. Les droits de modification du projet, de lecture et de géocodage Zoning sont requis. Les points sans localisation restent inconnus. Le brouillon conserve toutes les durées renseignées, y compris zéro. Le cache routier de l’entité fournit les tracés au PDF. Le bouton permet de reprendre un calcul partiel.

### Interventions issues des tâches

Réactiver le module dans chaque entité après mise à jour. La migration ajoute la clé facultative `fk_task` aux visites avec unicité par tournée. Elle rend visible l’effectif initialement masqué et crée la sélection native de services `lmdb_services` sur les tâches. Les anciennes lignes restent manuelles.

Choisir une tâche commencée ou sans date de début sur un projet ouvert. La charge prévue divisée par l’effectif doit rester sous le plafond. La tournée garde une copie de travail des horaires, de la durée, du site et des contraintes pour ses simulations. Modifier une visite ne modifie pas la tâche. Le bouton + ouvre la création native puis revient au brouillon.

Les services accessibles de l’entité déterminent les prestations initiales via PowerPlantPV actif et son dictionnaire de maintenance. Sinon, le service ou à défaut le libellé de la tâche est repris. Aucune durée n’est dupliquée par prestation. ClimatePlant reste en attente d’une interface publiée. La poignée utilise ↑ et ↓ au clavier.
