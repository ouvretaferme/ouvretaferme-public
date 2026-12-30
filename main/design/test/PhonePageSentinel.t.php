<?php
namespace design;

/**
 * Test-sentinelle : une page neuve nait lisible au téléphone.
 *
 * `PAGES` de `SocleContradictionSentinel` ne contrôle que les pages qu'on y inscrit. Du 2026-12-07 au 2026-12-23, 61
 * pages sont apparues, dont 7 renommées, et 56 n'y sont pas entrées comme migrées. Ici, toute page du site est connue, et
 * elle est dans l'un de ces trois états :
 * - « migrée » dans `PAGES` ;
 * - dans `BEFORE`, l'inventaire des pages qui existaient le jour de la règle (décidée le 2026-12-23) et qui ne sont pas
 *   encore migrées ;
 * - inscrite « à migrer » dans `PAGES`, avec dans `LATER` ce qu'elle attend.
 *
 * Une page est une vue d'un `.v.php` que rend un gabarit de plein écran (`TEMPLATES`). Un panneau, une réponse ajax et un
 * PDF n'en sont pas. Un écran qui remplace la page quand elle ne peut pas s'ouvrir (verrou, refus, 404) en est une : il
 * se lit au téléphone comme elle.
 *
 * Une page se reconnait au nom de sa vue : tel quel quand il commence par `/`, c'est alors son adresse, et
 * `/<package>/<fichier>:<nom>` sinon. Une vue nommée par son adresse peut donc changer de fichier, et une autre
 * d'application seulement. Les paramètres d'une adresse se lisent tous pareil (`getAddress()`).
 *
 * `PAGES` nomme une page par l'adresse que l'utilisateur ouvre, que sa vue ne porte pas toujours : `/ferme/{id}/assolement`
 * est rendue par `/series/index:soil`. `SCREENS` donne alors à la vue ses adresses, et `BEFORE` les porte à la place du
 * nom de la vue. Il donne de même à un second écran la page à laquelle il appartient. Une vue de `SCREENS` suit l'état de
 * chacune de ses adresses, qui se migrent une par une.
 *
 * `BEFORE` se compare dans les deux sens : une page migrée ou disparue en sort, par le lot qui la migre ou la retire. Une
 * page migrée puis remise « à migrer », ou retirée de `PAGES`, redevient donc inconnue. Une page renommée change la clé
 * de sa ligne. `BEFORE_COUNT` borne la liste, qui n'accueille pas de page neuve.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - une page dite « migrée » qui ne l'est pas : c'est la contre-recette du skill `migrer-mobile` qui le prouve ;
 * - un écran neuf dans une vue qui existe, par un onglet ou une étape (`accounting/fees/view/fees.v.php`) ;
 * - une page écrite hors d'une vue de `.v.php`, par une `DataAction` (`framework/session/lib/Session.l.php`) par exemple,
 *   ou par une classe de vue dont le nom ne finit pas par `View` ;
 * - une adresse que `SCREENS` oublie de donner à une vue qui en sert plusieurs, ou qu'il garde quand plus rien ne l'ouvre,
 *   et un nom ajouté à une vue connue : les adresses ne se confrontent pas aux routes ;
 * - un panneau ;
 * - une page neuve déclarée à tort comme l'écran d'une autre dans `SCREENS`, ou mise dans `BEFORE` à la place d'une ligne
 *   retirée tant que `BEFORE_COUNT` n'a pas baissé.
 *
 * Lancement : dev/test package=design file=PhonePageSentinel
 */
class PhonePageSentinelTest extends \dev\SentinelTest {

	const PAGE = 'page';
	const PANEL = 'panneau';
	const AJAX = 'réponse ajax';
	const PDF = 'PDF';

	// Le premier ancêtre qui convient l'emporte : PanelTemplate étend RootTemplate et passe avant lui
	const TEMPLATES = [
		'PanelTemplate' => self::PANEL,
		'RootTemplate' => self::PAGE,
		'HtmlTemplate' => self::PAGE,
		'DynamicTemplate' => self::PAGE,
		'CommunityCommonTemplate' => self::PAGE,
		'JsonTemplate' => self::AJAX,
		'PdfTemplate' => self::PDF,
	];

	const UNKNOWN = 'unknown';
	const WAITING = 'waiting';
	const NAMED = 'named';
	const ORPHAN = 'orphan';
	const GONE = 'gone';
	const MIGRATED = 'migrated';
	const REASON = 'reason';
	const SCREEN = 'screen';

	const GESTURES = [
		self::UNKNOWN => 'page neuve sans format téléphone : l\'inscrire dans PAGES de SocleContradictionSentinel, la migrer et l\'y passer « migrée » (skill migrer-mobile). Une page renommée garde sa ligne, dont la clé change. Un second écran d\'une page, ou une page que PAGES inscrit à une autre adresse que le nom de sa vue, se déclare dans SCREENS',
		self::WAITING => 'page « à migrer » dans PAGES sans être de celles d\'avant la règle : la migrer avant le push, ou écrire dans LATER ce qu\'elle attend',
		self::NAMED => 'ligne de BEFORE au nom d\'une vue à laquelle SCREENS donne ses adresses : la remplacer par une ligne pour chacune de ces adresses qui n\'est pas migrée',
		self::ORPHAN => 'écran auquel SCREENS ne donne pas de page, ou donne une adresse que ni PAGES ni BEFORE ne connaissent. Adresse fausse ou absente : l\'écrire. Page neuve : l\'inscrire dans PAGES à cette adresse, la migrer et l\'y passer « migrée » (skill migrer-mobile). Page d\'avant la règle : lui donner sa ligne dans BEFORE',
		self::GONE => 'ligne qui ne mène à aucune page. Page partie : retirer la ligne. Page renommée : changer sa clé. Page dont la vue porte un autre nom que l\'adresse : déclarer la vue dans SCREENS, avec toutes les adresses qui l\'ouvrent',
		self::MIGRATED => 'page migrée, encore dans BEFORE : en retirer la ligne',
		self::REASON => 'ligne de LATER à retirer, sa page étant partie, migrée, absente de PAGES ou déjà dans BEFORE, ou à compléter de ce que la page attend',
		self::SCREEN => 'écran parti du code : en retirer la ligne de SCREENS',
	];

	// Le nombre de pages de BEFORE la dernière fois qu'il a été relevé (`countBefore()`) : il ne fait que baisser
	const BEFORE_COUNT = 474;

	// Les pages d'avant la règle qui restent à migrer, chacune au nom de sa vue, ou à ses adresses quand SCREENS les donne
	const BEFORE = [
		'/' => 1,
		'/@/analyses/comptabilite-3d' => 1,
		'/@/banque/operation/{id}' => 1,
		'/@/banque/operations' => 1,
		'/@/cahier-de-caisse' => 1,
		'/@/cahier-de-caisse/operation/{id}' => 1,
		'/@/company/accountingHelp' => 1,
		'/@/configuration/accounting' => 1,
		'/@/emprunt/{id}' => 1,
		'/@/emprunts' => 1,
		'/@/facturation-electronique/achats/' => 1,
		'/@/facturation-electronique/e-reporting/' => 1,
		'/@/facturation-electronique/facture/{id}' => 1,
		'/@/facturation-electronique/ventes/' => 1,
		'/@/immobilisations' => 1,
		'/@/immobilisations/acquisitions' => 1,
		'/@/immobilisations/simulation' => 1,
		'/@/import/achats' => 1,
		'/@/import/banque' => 1,
		'/@/import/importer' => 1,
		'/@/import/ventes' => 1,
		'/@/import/ventes:regulariser' => 1,
		'/@/import/ventes:synthese' => 1,
		'/@/journal/balance' => 1,
		'/@/journal/comptes-de-tiers' => 1,
		'/@/journal/grand-livre' => 1,
		'/@/journal/journalCode' => 1,
		'/@/journal/livre-journal' => 1,
		'/@/journal/livre-journal-des-recettes' => 1,
		'/@/journal/operation/{id}' => 1,
		'/@/journal/registre-des-achats' => 1,
		'/@/journal/trames' => 1,
		'/@/liasse-fiscale' => 1,
		'/@/liasse-fiscale:send' => 1,
		'/@/mes-justificatifs' => 1,
		'/@/previsionnel-financier' => 1,
		'/@/vente-externe/{id}' => 1,
		'/@/ventes-a-importer' => 1,
		'/abonnement/{id}' => 1,
		'/account/ancillary:cancel' => 1,
		'/account/ancillary:move' => 1,
		'/account/index:index' => 1,
		'/account/index:start' => 1,
		'/admin/statistics' => 1,
		'/aid/admin/aid' => 1,
		'/aid/admin/deposit' => 1,
		'/aid/admin/:coverage' => 1,
		'/aid/admin/' => 1,
		'/aid/admin/:review' => 1,
		'/aides-agricoles' => 1,
		'/amap/admin/' => 1,
		'/analyze/index:analyzeReport' => 1,
		'/analyze/report:create' => 1,
		'/api/admin/request/{id}' => 1,
		'/api/authorize:official' => 1,
		'/api/demande' => 1,
		'/api/demandes' => 1,
		'/api/oauth/authorize' => 1,
		'/asset/csv:importFile' => 1,
		'/asset/csv:index' => 1,
		'/autres-groupes' => 1,
		'/banque/imports' => 1,
		'/build/build:access' => 1,
		'/build/build:acknowledgments' => 1,
		'/build/build:acknowledgmentsPublic' => 1,
		'/build/build:contributePublic' => 1,
		'/build/build:design' => 1,
		'/build/build:disclosurePublic' => 1,
		'/cagnotte/{id}' => 1,
		'/caisse-mobile/oauth' => 1,
		'/caisse/coquille' => 1,
		'/cash/archives:index' => 1,
		'/cash/index:get' => 1,
		'/client/{id}' => 1,
		'/commande/{id}' => 1,
		'/commande/{id}/carte' => 1,
		'/commandes/particuliers' => 1,
		'/commandes/professionnels/{structure}' => 1,
		'/communaute/badges' => 1,
		'/communaute/categories' => 1,
		'/communaute/chiffres' => 1,
		'/communaute/equipe' => 1,
		'/communaute/instantane/{id}' => 1,
		'/communaute/moderation' => 1,
		'/communaute/notifications/arreter' => 1,
		'/communaute/projets' => 1,
		'/communaute/projets/{id}' => 1,
		'/communaute/sujet/{id}' => 1,
		'/communaute/sujets-suivis' => 1,
		'/communication/admin/note:create' => 1,
		'/communication/admin/note' => 1,
		'/communication/webinaire:create' => 1,
		'/company/accountingHelp:locked' => 1,
		'/company/admin/proofEmail' => 1,
		'/company/admin/proofRegister' => 1,
		'/company/configuration:reset' => 1,
		'/company/configuration:updateAncillaryActivity' => 1,
		'/company/configuration:updatePreaccounting' => 1,
		'/comptabilite/decouvrir' => 1,
		'/comptabilite/demarrer' => 1,
		'/comptabilite/parametrer' => 1,
		'/data/admin/accountingHelp/{id}' => 1,
		'/data/admin/accountingHelp' => 1,
		'/declaration-de-tva' => 1,
		'/declaration-de-tva/envoyer' => 1,
		'/declaration-des-honoraires' => 1,
		'/design/' => 1,
		'/design/abonnements' => 1,
		'/design/categories' => 1,
		'/design/friends' => 1,
		'/design/pdf' => 1,
		'/design/plants' => 1,
		'/design/web-mobile' => 1,
		'/dev/admin/' => 1,
		'/exploration/aid:index' => 1,
		'/exploration/aid:sheet' => 1,
		'/exploration/aid:throttled' => 1,
		'/exploration/catalog:index' => 1,
		'/exploration/composition:closed' => 1,
		'/exploration/composition:home' => 1,
		'/exploration/composition:plan' => 1,
		'/exploration/composition:start' => 1,
		'/exploration/density:index' => 1,
		'/exploration/fertilization:index' => 1,
		'/exploration/itinerary:get' => 1,
		'/exploration/itinerary:index' => 1,
		'/exploration/itinerary:locked' => 1,
		'/exploration/library:closed' => 1,
		'/exploration/library:index' => 1,
		'/exploration/library:plant' => 1,
		'/exploration/map:locked' => 1,
		'/exploration/quotation:index' => 1,
		'/facture/{id}' => 1,
		'/factures/particuliers' => 1,
		'/faq' => 1,
		'/ferme/{id}' => 1,
		'/ferme/{id}/accueil' => 1,
		'/ferme/{id}/accueil/nouveau' => 1,
		'/ferme/{id}/accueil/personnaliser' => 1,
		'/ferme/{id}/amap/{amap}/contrats/{contract@int}/type' => 1,
		'/ferme/{id}/amap/{amap}/distributions/{distribution}/feuille' => 1,
		'/ferme/{id}/amap/{amap}/reglements/echeances/{date}' => 1,
		'/ferme/{id}/archives' => 1,
		'/ferme/{id}/bibliotheque' => 1,
		'/ferme/{id}/bibliotheque/{plant}' => 1,
		'/ferme/{id}/bilan' => 1,
		'/ferme/{id}/boutique/{shop}' => 1,
		'/ferme/{id}/boutiques' => 1,
		'/ferme/{id}/cagnottes' => 1,
		'/ferme/{id}/caisse' => 1,
		'/ferme/{id}/campagnes' => 1,
		'/ferme/{id}/catalogues' => 1,
		'/ferme/{id}/configuration/adherents' => 1,
		'/ferme/{id}/configuration/commercialisation' => 1,
		'/ferme/{id}/configuration/production' => 1,
		'/ferme/{id}/configuration/stripe' => 1,
		'/ferme/{id}/configuration/sumup' => 1,
		'/ferme/{id}/configuration/sumup/avantage' => 1,
		'/ferme/{id}/contacts' => 1,
		'/ferme/{id}/distributions/{distribution}/feuille' => 1,
		'/ferme/{id}/equipe/recapitulatif' => 1,
		'/ferme/{id}/etiquettes' => 1,
		'/ferme/{id}/factures' => 1,
		'/ferme/{id}/fonctionnalites' => 1,
		'/ferme/{id}/meteo' => 1,
		'/ferme/{id}/notes' => 1,
		'/ferme/{id}/notifications' => 1,
		'/ferme/{id}/notifications/reglages' => 1,
		'/ferme/{id}/outils' => 1,
		'/ferme/{id}/outils/aides' => 1,
		'/ferme/{id}/outils/aides/{aid@int}' => 1,
		'/ferme/{id}/outils/densites' => 1,
		'/ferme/{id}/outils/eau' => 1,
		'/ferme/{id}/outils/fertilisation' => 1,
		'/ferme/{id}/outils/materiel' => 1,
		'/ferme/{id}/outils/pluviometrie' => 1,
		'/ferme/{id}/outils/produits' => 1,
		'/ferme/{id}/outils/traitement' => 1,
		'/ferme/{id}/paniers' => 1,
		'/ferme/{id}/producteurs/contrats' => 1,
		'/ferme/{id}/produits' => 1,
		'/ferme/{id}/releves-de-prix' => 1,
		'/ferme/{id}/releves-de-prix/methode' => 1,
		'/ferme/{id}/releves-de-prix/regions' => 1,
		'/ferme/{id}/releves-de-prix/regions/{area}' => 1,
		'/ferme/{id}/releves-de-prix/resultats' => 1,
		'/ferme/{id}/stocks' => 1,
		'/ferme/{id}/varietes' => 1,
		'/ferme/{id}/varietes/criteres' => 1,
		'/ferme/{structure}/3d/{token}' => 1,
		'/ferme/{structure}/rapport/{id@int}' => 1,
		'/ferme/{structure}/serie/{id@int}' => 1,
		'/financialYear/archives:index' => 1,
		'/financialYear/fec:finish' => 1,
		'/financialYear/fec:import' => 1,
		'/financialYear/index:close' => 1,
		'/financialYear/index:closeCashReceipts' => 1,
		'/financialYear/index:closeHasVatGate' => 1,
		'/financialYear/index:open' => 1,
		'/financialYear/index:reclose' => 1,
		'/financialYear/inventory:index' => 1,
		'/financialYear/review:hasVatGate' => 1,
		'/financialYear/review:index' => 1,
		'/financialYear/selfConsumption:index' => 1,
		'/fonctionnalite/{feature}' => 1,
		'/formation/lecon/{id}' => 1,
		'/formation/module/{token}/lecon/{id}' => 1,
		'/formation/{id}' => 1,
		'/formations/compte' => 1,
		'/forum/index:closed' => 1,
		'/forum/index:locked' => 1,
		'/groupe/{id}/aides' => 1,
		'/groupe/{id}/aides/{aid@int}' => 1,
		'/groupe/{id}/bibliotheque' => 1,
		'/groupe/{id}/comparer' => 1,
		'/groupe/{id}/releves-de-prix/collecte/{collect}/regions' => 1,
		'/groupe/{id}/releves-de-prix/collecte/{collect}/regions/{area}' => 1,
		'/historique' => 1,
		'/hors-demo' => 1,
		'/immobilisation/{id}' => 1,
		'/import-comptabilite' => 1,
		'/infolettre' => 1,
		'/journal/pattern:createFromOperations' => 1,
		'/journal/pattern:update' => 1,
		'/learning/course:start' => 1,
		'/learning/course:startCommunity' => 1,
		'/learning/help:article' => 1,
		'/learning/lesson:edition' => 1,
		'/learning/lesson:editionCommunity' => 1,
		'/learning/public:accountRequired' => 1,
		'/local/connection:logIn' => 1,
		'/local/connection:signUp' => 1,
		'/local/error:404' => 1,
		'/local/espace-client' => 1,
		'/local/password:forgotten' => 1,
		'/local/password:loginLink' => 1,
		'/local/password:loginLinkFailed' => 1,
		'/local/password:reset' => 1,
		'/local/password:resetFailed' => 1,
		'/local/public:amap' => 1,
		'/local/recherche' => 1,
		'/local/space:order' => 1,
		'/local/verify:check' => 1,
		'/local/{name}' => 1,
		'/main/account:index' => 1,
		'/main/doc:anchors' => 1,
		'/main/error:403' => 1,
		'/main/error:403Sandbox' => 1,
		'/main/error:404' => 1,
		'/main/maintenance:index' => 1,
		'/main/outside:index' => 1,
		'/map/admin/decorUpload' => 1,
		'/map/configuration:updateCrop' => 1,
		'/map/map:map' => 1,
		'/map/map:plan' => 1,
		'/map/onboarding:start' => 1,
		'/map/public:closed' => 1,
		'/map/scene:scene' => 1,
		'/mcp/ai:index' => 1,
		'/mes-commandes' => 1,
		'/mes-copies' => 1,
		'/mes-formations' => 1,
		'/obligations' => 1,
		'/optIn/{structure}/{checksum}' => 1,
		'/overview/analysis:patrimoine' => 1,
		'/overview/analysis:resultat' => 1,
		'/overview/analysis:tresorerie' => 1,
		'/overview/analysis:tva' => 1,
		'/overview/index:ancillary-result' => 1,
		'/overview/index:balance-sheet' => 1,
		'/overview/index:financial-year' => 1,
		'/overview/index:income-statement' => 1,
		'/overview/index:management-file' => 1,
		'/overview/index:sig' => 1,
		'/paiement' => 1,
		'/paiement/facturation' => 1,
		'/pass/offer:create' => 1,
		'/pass/public:authenticate' => 1,
		'/pass/public:confirmationCanceled' => 1,
		'/pass/public:unavailable' => 1,
		'/payment/method:manage' => 1,
		'/pdp/index:connected' => 1,
		'/pdp/index:index' => 1,
		'/pdp/index:onboarding' => 1,
		'/planning/absence:absence' => 1,
		'/planning/harvestWeek:harvestWeek' => 1,
		'/planning/taskDay:taskDay' => 1,
		'/planning/taskWeek:customize' => 1,
		'/planning/taskWeek:taskWeek' => 1,
		'/planning/taskYear:taskYear' => 1,
		'/planning/timeDay:timeDay' => 1,
		'/planning/timeDay:timeDayWithoutTime' => 1,
		'/plant/plant:plant' => 1,
		'/preaccounting/index:index' => 1,
		'/preaccounting/index:noPreaccounting' => 1,
		'/preaccounting/reconciliate:index' => 1,
		'/presentation/aides:selection' => 1,
		'/presentation/archives' => 1,
		'/presentation/conformite' => 1,
		'/presentation/data' => 1,
		'/presentation/faq' => 1,
		'/presentation/formations' => 1,
		'/presentation/formations-comptabilite' => 1,
		'/presentation/index:anonymous' => 1,
		'/presentation/intelligence-artificielle' => 1,
		'/presentation/invitation' => 1,
		'/presentation/lettre' => 1,
		'/presentation/mentions-legales' => 1,
		'/presentation/nouvelles-offres' => 1,
		'/presentation/offres' => 1,
		'/presentation/producteurs' => 1,
		'/presentation/service' => 1,
		'/presentation/tableau' => 1,
		'/product/category:manage' => 1,
		'/product/csv:importProductFile' => 1,
		'/product/csv:importProducts' => 1,
		'/product/unit:manage' => 1,
		'/produit/{id}' => 1,
		'/project/project:progress' => 1,
		'/project/project:reminderKey' => 1,
		'/projection/projection:hasVat' => 1,
		'/proof/mine:index' => 1,
		'/proof/proof:index' => 1,
		'/releves-de-prix' => 1,
		'/releves-de-prix/contribuer' => 1,
		'/releves-de-prix/rappel/{structure}/{checksum}' => 1,
		'/reseau/{fqn}/releves-de-prix' => 1,
		'/reseau/{fqn}/releves-de-prix/invitation/{invitation}' => 1,
		'/reseau/{fqn}/releves-de-prix/reponse/{response}' => 1,
		'/reseau/{fqn}/releves-de-prix/{hash}' => 1,
		'/restitution/adherents' => 1,
		'/restitution/adherents/demandes' => 1,
		'/restitution/amap' => 1,
		'/securing/admin/log' => 1,
		'/security/admin/access' => 1,
		'/selling/admin/external' => 1,
		'/selling/campaign:create' => 1,
		'/selling/campaign:get' => 1,
		'/selling/configuration:updateCommercialisation' => 1,
		'/selling/configuration:updateDocuments' => 1,
		'/selling/configuration:updateWallet' => 1,
		'/selling/csv:importCustomerFile' => 1,
		'/selling/csv:importCustomers' => 1,
		'/selling/csv:importPriceFile' => 1,
		'/selling/csv:importPrices' => 1,
		'/selling/customerGroup:get' => 1,
		'/selling/customerGroup:manage' => 1,
		'/selling/index:analyzeSelling' => 1,
		'/selling/index:sellingCustomers' => 1,
		'/selling/index:sellingPurchases' => 1,
		'/selling/index:sellingSales' => 1,
		'/selling/market:refused' => 1,
		'/selling/sale:saleCommunity' => 1,
		'/selling/sale:salePlain' => 1,
		'/selling/sale:salePreparing' => 1,
		'/sequence/index:sequence' => 1,
		'/sequence/sequence:display' => 1,
		'/series/analyze:tasks' => 1,
		'/series/copy:analyze' => 1,
		'/series/csv:importCultivations' => 1,
		'/series/csv:importFile' => 1,
		'/series/forecastSold:forecastSold' => 1,
		'/series/gardenChairs:gardenChairs' => 1,
		'/series/index:analyzeCultivation' => 1,
		'/series/index:analyzeWorkingTime' => 1,
		'/series/index:forecast' => 1,
		'/series/index:scene' => 1,
		'/series/index:seedling' => 1,
		'/series/index:series' => 1,
		'/series/index:soil' => 1,
		'/series/nursery:nursery' => 1,
		'/shop/configuration:update' => 1,
		'/shop/index:create' => 1,
		'/shop/index:website' => 1,
		'/shop/point:manage' => 1,
		'/shop/public/audit' => 1,
		'/shop/public/{fqn}/abonnement/{offer}' => 1,
		'/shop/public/{fqn}/abonnement/{offer}/confirmation' => 1,
		'/shop/public/{fqn}/abonnement/{offer}/paiement' => 1,
		'/shop/public/{fqn}/{date}/carte' => 1,
		'/shop/public/{fqn}/{date}/confirmation' => 1,
		'/shop/public/{fqn}/{date}/paiement' => 1,
		'/shop/public/{fqn}/{date}/panier' => 1,
		'/shop/public:authenticateAccount' => 1,
		'/shop/public:authenticateAll' => 1,
		'/shop/public:confirmationCanceled' => 1,
		'/shop/public:confirmationEmpty' => 1,
		'/shop/public:denied' => 1,
		'/shop/public:sharedPayment' => 1,
		'/shop/public:shop' => 1,
		'/stripe/card:network' => 1,
		'/structure/apiKey:authorize' => 1,
		'/structure/apiKey:manage' => 1,
		'/structure/apiKey:mcpClosed' => 1,
		'/structure/configuration:updateEmail' => 1,
		'/structure/configuration:updateVat' => 1,
		'/structure/invite:join' => 1,
		'/structure/invite:welcome' => 1,
		'/structure/member:show' => 1,
		'/structure/role:show' => 1,
		'/structure/structure:createRefused' => 1,
		'/structure/structure:export' => 1,
		'/structure/structure:import' => 1,
		'/structure/structure:start' => 1,
		'/structure/structure:update' => 1,
		'/structure/structure:updateProfile' => 1,
		'/structure/structure:updateProfileEdit' => 1,
		'/structure/structureSentinel:index' => 1,
		'/structure/survey:surveyMain' => 1,
		'/structure/survey:surveyStructure' => 1,
		'/structure/system:update' => 1,
		'/structure/system:updateProductions' => 1,
		'/structure/tip:index' => 1,
		'/subscription/closed:index' => 1,
		'/subscription/index:amap' => 1,
		'/subscription/index:history' => 1,
		'/subscription/index:index' => 1,
		'/sumup/public:sumup' => 1,
		'/taxReturn/index:ancillaryCorporate' => 1,
		'/taxReturn/index:ancillaryIncomplete' => 1,
		'/taxReturn/index:form2033' => 1,
		'/taxReturn/index:form2143' => 1,
		'/taxReturn/index:gate' => 1,
		'/taxReturn/index:legalForm' => 1,
		'/taxReturn/index:microCorporate' => 1,
		'/taxReturn/index:noReturn' => 1,
		'/taxReturn/index:notProduced' => 1,
		'/taxReturn/index:plan' => 1,
		'/thirdParty/csv:importThirdParties' => 1,
		'/thirdParty/csv:importThirdPartyFile' => 1,
		'/thirdParty/index:index' => 1,
		'/thirdParty/index:view' => 1,
		'/toolbox/composition:home' => 1,
		'/toolbox/composition:plan' => 1,
		'/toolbox/composition:start' => 1,
		'/toolbox/compositionSale:page' => 1,
		'/user/admin/agent' => 1,
		'/user/admin/avatarUpload' => 1,
		'/user/admin/ban' => 1,
		'/user/admin/connection:user' => 1,
		'/user/close:index' => 1,
		'/user/forgotten:set' => 1,
		'/user/forgotten:setFailed' => 1,
		'/user/log:forgottenPassword' => 1,
		'/user/log:form' => 1,
		'/user/signUp:signUp' => 1,
		'/user/tab:browser' => 1,
		'/user/tab:host' => 1,
		'/user/update:email' => 1,
		'/user/update:emailVerified' => 1,
		'/user/update:password' => 1,
		'/user/verify:check' => 1,
		'/vat/vat:hasVatGate' => 1,
		'/vat/vat:legalGate' => 1,
		'/vente/{id}/marche' => 1,
		'/vente/{id}/marche/articles' => 1,
		'/vente/{id}/marche/configuration' => 1,
		'/vente/{id}/marche/encours/{subId}' => 1,
		'/vente/{id}/marche/postes' => 1,
		'/vente/{id}/marche/vente/{subId}' => 1,
		'/vente/{id}/marche/ventes' => 1,
		'/website/manage:index' => 1,
		'/website/news:create' => 1,
		'/website/news:update' => 1,
		'/website/public:404' => 1,
		'/website/public:nothing' => 1,
		'/website/public:public' => 1,
		'/website/webpage:updateContent' => 1,
		'/work/action:manage' => 1,
		'/work/category:manage' => 1,
		'/work/supplier:manage' => 1,
		'/work/tool:manage' => 1,
		'/yesterday/login:refused' => 1,
		'/yesterday/open' => 1,
	];

	// Les vues dont le nom n'est pas l'adresse de leur page, avec chacune des adresses qui les ouvrent
	const SCREENS = [
		'/amap/sheet:get' => ['/ferme/{id}/distributions/{distribution}/feuille', '/ferme/{id}/amap/{amap}/distributions/{distribution}/feuille'],
		'/animal/species:manage' => ['/ferme/{id}/elevage/especes', '/ferme/{id}/elevage/especes/{status}'],
		'/forum/guidelines:index' => ['/communaute/regles'],
		'/exploration/map:plantings' => ['/communaute/carte'],
		'/exploration/map:harvests' => ['/communaute/carte/recoltes'],
		'/exploration/map:sightings' => ['/communaute/carte/alertes'],
		'/exploration/map:producers' => ['/communaute/carte/producteurs'],
		'/project/project:board' => ['/communaute/categorie/{id}/projets'],
		'/project/project:settings' => ['/communaute/projets/{id}/reglages'],
		'/build/build:index' => ['/communaute/construire'],
		'/build/build:mine' => ['/communaute/construire/mes-applications'],
		'/build/build:contributions' => ['/communaute/construire/contributions'],
		'/build/build:start' => ['/communaute/construire/demarrer'],
		'/build/build:kit' => ['/communaute/construire/kit'],
		'/build/build:designSystem' => ['/communaute/construire/design-system'],
		'/build/build:sandbox' => ['/communaute/construire/bac-a-sable'],
		'/build/build:contribute' => ['/communaute/construire/contribuer'],
		'/build/build:propose' => ['/communaute/construire/contribuer/proposer'],
		'/build/build:rules' => ['/communaute/construire/contribuer/regles'],
		'/build/build:disclosure' => ['/communaute/construire/contribuer/signalement'],
		'/build/build:request' => ['/communaute/construire/demande-api'],
		'/build/build:requests' => ['/communaute/construire/demandes-api'],
		'/build/build:accessList' => ['/communaute/construire/acces-api'],
		'/project/project:get' => ['/communaute/projets/{id}'],
		'/project/project:application' => ['/communaute/projets/{id}'],
		'/project/project:contribution' => ['/communaute/projets/{id}'],
		'/build/build:documentation' => ['/communaute/construire/documentation'],
		'/build/build:documentationPage' => ['/communaute/construire/documentation/{page}'],
		'/learning/course:bilan' => ['/formation/{id}/bilan'],
		'/learning/course:bilanCommunity' => ['/formation/{id}/bilan'],
		'/learning/course:edition' => ['/formation/{id}/edition'],
		'/learning/course:editionCommunity' => ['/formation/{id}/edition'],
		'/learning/help:articles' => ['/articles/'],
		'/learning/help:section' => ['/aide/{section}'],
		'/main/index:logged' => ['/'],
		'/sumup/public:sumupWaiting' => ['/sumup/public:sumup'],
		'/structure/admin/index:index' => ['/structure/admin/'],
		'/user/admin/index:index' => ['/user/admin/'],
		'/user/admin/avatarUpload:index' => ['/user/admin/avatarUpload'],
		'/user/admin/ban:index' => ['/user/admin/ban'],
		'/user/admin/connection:index' => ['/user/admin/connection'],
		'/user/admin/log:index' => ['/user/admin/log'],
		'/user/admin/loginAttempt:index' => ['/user/admin/loginAttempt'],
		'/learning/admin/theme:index' => ['/learning/admin/theme'],
		'/learning/admin/course:index' => ['/learning/admin/course'],
		'/subscription/admin/renewal:index' => ['/subscription/admin/renewal'],
		'/subscription/admin/trial:index' => ['/subscription/admin/trial'],
		'/securing/admin/log:index' => ['/securing/admin/log'],
		'/map/admin/decorUpload:index' => ['/map/admin/decorUpload'],
		'/amap/admin/index:index' => ['/amap/admin/'],
		'/local/admin/index:index' => ['/local/admin/'],
		'/local/public:search' => ['/local/recherche'],
		'/local/public:structure' => ['/local/{name}'],
		'/local/space:space' => ['/local/espace-client'],
		'/payment/admin/index:index' => ['/payment/admin/'],
		'/selling/admin/externalRegister:index' => ['/selling/admin/externalRegister'],
		'/company/admin/proofRegister:index' => ['/company/admin/proofRegister'],
		'/company/admin/proofEmail:index' => ['/company/admin/proofEmail'],
		'/data/admin/accountingHelp:index' => ['/data/admin/accountingHelp'],
		'/admin/accountingStructure:index' => ['/admin/accountingStructure'],
		'/invoicing/admin/index:log' => ['/invoicing/admin/:log'],
		'/ediRegister/admin/transmissionRegister:index' => ['/ediRegister/admin/transmissionRegister'],
		'/ediRegister/admin/transmission:index' => ['/ediRegister/admin/transmission'],
		'/dev/admin/index:index' => ['/dev/admin/'],
		'/api/admin/index:index' => ['/api/admin/'],
		'/api/admin/index:log' => ['/api/admin/:log'],
		'/api/admin/index:webhook' => ['/api/admin/:webhook'],
		'/lawWatch/admin/index:index' => ['/lawWatch/admin/'],
		'/security/admin/access:index' => ['/security/admin/access'],
		'/aid/admin/index:index' => ['/aid/admin/'],
		'/aid/admin/index:review' => ['/aid/admin/:review'],
		'/aid/admin/index:coverage' => ['/aid/admin/:coverage'],
		'/aid/admin/deposit:index' => ['/aid/admin/deposit'],
		'/aid/admin/aid:index' => ['/aid/admin/aid'],
		'/admin/statistics:index' => ['/admin/statistics'],
		'/communication/admin/note:index' => ['/communication/admin/note'],
		'/company/admin/proof:index' => ['/company/admin/proof'],
		'/selling/admin/external:index' => ['/selling/admin/external'],
		'/user/admin/agent:index' => ['/user/admin/agent'],
		'/design/categories:index' => ['/design/categories'],
		'/design/friends:index' => ['/design/friends'],
		'/design/pdf:index' => ['/design/pdf'],
		'/design/plants:index' => ['/design/plants'],
		'/yesterday/open:index' => ['/yesterday/open'],
		'/search/search:page' => ['/ferme/{id}/chercher'],
		'/trial/trial:entry' => ['/groupe/{id}/essais/{trial@int}/saisie'],
		'/pass/index:arrival' => ['/ferme/{id}/abonnements'],
		'/pass/offer:arrival' => ['/pass/offer:create'],
		'/pass/link:authenticate' => ['/s-abonner/{key}'],
		'/pass/link:dead' => ['/s-abonner/{key}'],
	];

	// Les pages neuves inscrites « à migrer » dans PAGES, à l'adresse qu'elles y ont, avec ce que chacune attend
	const LATER = [
		'/pass/offer:website?id={id}' => 'widget.css, la feuille des blocs qu\'un site internet pose et que cet écran montre : elle contredit encore le socle',
		'/s-abonner/{key}' => 'les feuilles de la boutique (shop.css, basket.css), dont elle reprend les composants et qui contredisent encore le socle : elle se migre avec `/shop/public/{fqn}/abonnement/{offer}`',
		'/s-abonner/{key}/paiement' => 'les mêmes feuilles : elle se migre avec `/shop/public/{fqn}/abonnement/{offer}/paiement`',
		'/s-abonner/{key}/confirmation' => 'les mêmes feuilles : elle se migre avec `/shop/public/{fqn}/abonnement/{offer}/confirmation`',
	];

	private array $pages = [];
	private array $unread = [];

	public function init() {

		foreach(\dev\SentinelLib::getFiles('.v.php') as $file => $path) {

			[$views, $unread] = self::readViews($file, file_get_contents($path));

			foreach($views as $view) {
				if($view['kind'] === self::PAGE) {
					$this->pages[] = $view;
				}
			}

			array_push($this->unread, ...$unread);

		}

	}

	/**
	 * Les vues d'un `.v.php`, chacune avec ses adresses et ce que rend son gabarit, puis celles dont le nom ou le gabarit
	 * ne se lit pas. Le gabarit est le type du paramètre qui suit `$data` ; une vue dont la closure est rangée dans une
	 * variable, ou rendue par une fonction rangée dans une variable, se lit là où la variable est posée.
	 *
	 * @return array{array<array{place: string, names: string[], kind: string}>, string[]}
	 */
	public static function readViews(string $file, string $code): array {

		$tokens = \dev\SentinelLib::getTokens($code);
		$variables = [];
		$views = [];
		$unread = [];

		foreach($tokens as $position => [$type, $text, $line]) {

			if($type === T_VARIABLE and ($tokens[$position + 1][0] ?? NULL) === '=') {
				$variables[$text] = $position + 2;
			}

			if($type !== T_NEW or str_ends_with($tokens[$position + 1][1], 'View') === FALSE or $tokens[$position + 2][0] !== '(') {
				continue;
			}

			[$names, $closure] = self::readNames($tokens, $position + 3);

			$place = $file.':'.$line;

			if($names === []) {
				$unread[] = $place.' (nom de vue à écrire en chaîne ou en constante)';
				continue;
			}

			$template = self::readTemplate($tokens, $variables[$tokens[$closure][1]] ?? $closure);

			if($template === NULL) {
				$unread[] = $place.' (gabarit à écrire en type du paramètre qui suit $data)';
				continue;
			}

			$kind = self::getKind($template);

			if($kind === NULL) {
				$unread[] = $place.' (gabarit '.$template.' à classer dans TEMPLATES)';
				continue;
			}

			$views[] = [
				'place' => $place,
				'names' => array_map(fn(string $name) => str_starts_with($name, '/') ? $name : self::getPrefix($file).$name, $names),
				'kind' => $kind,
			];

		}

		return [$views, $unread];

	}

	/**
	 * Les noms d'une vue, une chaîne, une constante ou un tableau des deux, et la position de l'argument qui les suit. Aucun
	 * nom quand l'un d'eux est calculé.
	 *
	 * @return array{string[], int}
	 */
	private static function readNames(array $tokens, int $position): array {

		$names = [];
		$isRead = TRUE;
		$end = ($tokens[$position][0] === '[') ? \dev\SentinelLib::getClosing($tokens, $position) + 1 : NULL;

		for($i = $position; $end === NULL ? in_array($tokens[$i][0], [',', ')'], TRUE) === FALSE : $i < $end; $i++) {

			[$type, $text] = $tokens[$i];

			if($type === T_CONSTANT_ENCAPSED_STRING) {
				$names[] = substr($text, 1, -1);
			} else if($type === T_DOUBLE_COLON) {
				$names[] = constant($tokens[$i - 1][1].'::'.$tokens[$i + 1][1]);
			} else if(
				in_array($type, ['[', ']', ','], TRUE) === FALSE and
				$tokens[$i - 1][0] !== T_DOUBLE_COLON and
				$tokens[$i + 1][0] !== T_DOUBLE_COLON
			) {
				$isRead = FALSE;
			}

		}

		return [$isRead ? $names : [], $i + 1];

	}

	private static function readTemplate(array $tokens, int $position): ?string {

		for($i = $position; isset($tokens[$i + 3]) and in_array($tokens[$i][0], ['{', ';'], TRUE) === FALSE; $i++) {

			if(
				$tokens[$i][1] === '$data' and
				$tokens[$i + 1][0] === ',' and
				in_array($tokens[$i + 2][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], TRUE) and
				$tokens[$i + 3][0] === T_VARIABLE
			) {
				return $tokens[$i + 2][1];
			}

		}

		return NULL;

	}

	private static function getKind(string $template): ?string {
		return array_find(self::TEMPLATES, fn(string $kind, string $class) => is_a($template, $class, TRUE));
	}

	private static function getPrefix(string $file): string {

		preg_match('#^[^/]+/([^/]+)/view/(.+)\.v\.php$#', $file, $match);

		return '/'.$match[1].'/'.$match[2].':';

	}

	/**
	 * L'adresse par laquelle deux écritures d'une même page se comparent : `/@/x`, `/{id}/x` et `/{structure@int}/x` sont
	 * la même, et `/website/manage?id={id}`, une page appelée avec des paramètres, est `/website/manage:index`.
	 */
	public static function getAddress(string $name): string {

		$path = strtok($name, '?');

		if($path !== $name and preg_match('#^(/\w+){2,}$#', $path) === 1) {
			$path .= ':index';
		}

		return preg_replace('#\{[^}]*\}|(?<=/)@(?=/|$)#', '{}', $path);

	}

	/**
	 * Les écarts entre les pages du code et leurs déclarations, rangés sous les clés de `GESTURES`.
	 *
	 * Une page est connue dès qu'un de ses noms l'est, et sa ligne de `BEFORE` se juge sur tous ses noms : une page migrée
	 * sous le second n'attend plus rien sous le premier. Les pages auxquelles un écran de `SCREENS` appartient se jugent une
	 * par une, chacune se migrant pour elle-même.
	 *
	 * @param array<array{place: string, names: string[]}> $views les pages du code
	 * @param array<string, string> $states l'état de chaque adresse de `PAGES`
	 * @param string[]|null $removed les adresses de `PAGES` dont l'export a retiré la page, NULL dans le dépôt de l'équipe
	 * @return array<string, string[]>
	 */
	public static function check(array $views, array $states, array $before, array $screens, array $later, ?array $removed = NULL): array {

		$errors = array_fill_keys(array_keys(self::GESTURES), []);

		$stateByAddress = self::indexByAddress($states);
		$beforeByAddress = self::indexByAddress($before);
		$laterByAddress = self::indexByAddress($later);

		$isMigrated = fn(string $address) => ($stateByAddress[$address] ?? NULL) === 'migrée';
		$isKnown = fn(string $address) => ($isMigrated($address) or isset($beforeByAddress[$address]) or isset($stateByAddress[$address], $laterByAddress[$address]));

		// Chaque adresse d'une page du code, avec toutes celles de cette page
		$reached = [];
		$viewByScreen = [];

		foreach($views as $view) {

			['place' => $place, 'names' => $names] = $view;

			$screen = array_find($names, fn(string $name) => isset($screens[$name]));

			if($screen !== NULL) {
				$viewByScreen[$screen] = $view;
				continue;
			}

			$addresses = array_map(self::getAddress(...), $names);
			$reached += array_fill_keys($addresses, $addresses);

			if(array_any($addresses, $isKnown) === FALSE) {
				$isWaiting = array_any($addresses, fn(string $address) => isset($stateByAddress[$address]));
				$errors[$isWaiting ? self::WAITING : self::UNKNOWN][] = $names[0].' ('.$place.')';
			}

		}

		foreach($viewByScreen as $screen => ['place' => $place, 'names' => $names]) {

			$pages = $screens[$screen];
			$isNamed = FALSE;

			foreach($names as $name) {

				$address = self::getAddress($name);

				if(isset($beforeByAddress[$address]) and in_array($address, array_map(self::getAddress(...), $pages), TRUE) === FALSE) {
					$errors[self::NAMED][] = $name.' ('.$place.'), à écrire '.implode(', ', $pages);
					$reached[$address] = [];
					$isNamed = TRUE;
				}

			}

			if($pages === []) {
				$errors[self::ORPHAN][] = $screen.' ('.$place.')';
			}

			foreach($pages as $page) {

				$address = self::getAddress($page);

				// Une page qui a sa propre vue, ou un autre écran, s'est jugée avec elle
				if(isset($reached[$address])) {
					continue;
				}

				$reached[$address] = [$address];

				// La ligne au nom de la vue est à remplacer d'abord : elle dit déjà que la page est d'avant la règle
				if($isNamed === FALSE and $isKnown($address) === FALSE) {
					$errors[isset($stateByAddress[$address]) ? self::WAITING : self::ORPHAN][] = $screen.' ('.$place.'), écran de '.$page;
				}

			}

		}

		foreach(array_diff(array_keys($states), $removed ?? []) as $page) {
			if(isset($reached[self::getAddress($page)]) === FALSE) {
				$errors[self::GONE][] = $page.' (PAGES)';
			}
		}

		// La copie publiée n'a pas toutes les pages que les listes suivantes déclarent pour le dépôt de l'équipe
		if($removed !== NULL) {
			return $errors;
		}

		foreach(array_keys($before) as $page) {

			$address = self::getAddress($page);

			if(isset($reached[$address]) === FALSE) {
				$errors[self::GONE][] = $page.' (BEFORE)';
			} else if(array_any($reached[$address], $isMigrated)) {
				$errors[self::MIGRATED][] = $page;
			}

		}

		foreach($later as $page => $reason) {

			$address = self::getAddress($page);

			if($reason === '' or isset($reached[$address]) === FALSE or ($stateByAddress[$address] ?? NULL) !== 'à migrer' or isset($beforeByAddress[$address])) {
				$errors[self::REASON][] = $page;
			}

		}

		$errors[self::SCREEN] = array_keys(array_diff_key($screens, $viewByScreen));

		return $errors;

	}

	/**
	 * Le nombre de pages de `BEFORE`. Une vue y a une ligne par adresse, que ces adresses soient ses noms ou que `SCREENS`
	 * les donne, et ne compte qu'une fois : passer de l'un à l'autre n'ajoute pas de page.
	 *
	 * @param array<array{place: string, names: string[]}> $views les pages du code
	 */
	public static function countBefore(array $views, array $before, array $screens): int {

		$remaining = self::indexByAddress($before);
		$count = 0;

		foreach($views as ['names' => $names]) {

			$addresses = array_flip(array_map(self::getAddress(...), $names));

			if(array_intersect_key($remaining, $addresses) !== []) {
				$remaining = array_diff_key($remaining, $addresses);
				$count++;
			}

		}

		// Les lignes d'un écran au-delà de sa première, triées : le compte ne dépend pas de l'ordre de SCREENS
		$others = [];

		foreach($screens as $pages) {
			$addresses = array_intersect(array_map(self::getAddress(...), $pages), array_keys($remaining));
			sort($addresses);
			$others += array_flip(array_slice($addresses, 1));
		}

		return $count + count($remaining) - count($others);

	}

	private static function indexByAddress(array $list): array {

		$indexed = [];

		foreach($list as $page => $value) {
			$indexed[self::getAddress($page)] = $value;
		}

		return $indexed;

	}

	public function testReader(): void {

		[$views, $unread] = self::readViews('app/pack/view/sub/index.v.php', <<<'PHP'
			<?php
			new AdaptativeView('get', function($data, StructureTemplate $t) {
				$render = fn($data, PanelTemplate $t) => 1;
			});
			new AdaptativeView(['/a/{id@int}', '/b'], static function($data, \shop\ShopTemplate $t) {});
			new AdaptativeView(\design\PhonePageSentinelTest::PDF, function($data, DynamicTemplate $t) {});
			new \HtmlView('html', function($data, HtmlTemplate $t) {});
			$closure = function($data, CommunityCommonTemplate $t) {};
			new AdaptativeView('variable', $closure);
			$factory = fn(string $name) => function($data, AjaxTemplate $t) use($name) {};
			new AdaptativeView('factory', $factory('x'));
			new AdaptativeView('panel', function($data, PanelTemplate $t) {});
			new JsonView('json', function($data, JsonTemplate $t) {});
			new HtmlView('pdf', function($data, AccountingPdfTemplate $t) {});
			new \util\DateUi('view');
			// new AdaptativeView('comment', function($data, StructureTemplate $t) {});
			new AdaptativeView('name-'.$x, function($data, StructureTemplate $t) {});
			new AdaptativeView('untyped', function($data, $t) {
				$inside = function($data, StructureTemplate $t) {};
			});
			new AdaptativeView('unknown', function($data, NeverTemplate $t) {});
			new AdaptativeView('base', function($data, SmartTemplate $t) {});
			new AdaptativeView(['/c', OTHER], function($data, StructureTemplate $t) {});
			new AdaptativeView('alone');
			new AdaptativeView('called', getClosure());
			new \util\ListView;
			new AdaptativeView('last', function($data, selling\MarketTemplate $t) {});
			PHP);

		$this->assertEquals([
			[self::PAGE, ['/pack/sub/index:get']],
			[self::PAGE, ['/a/{id@int}', '/b']],
			[self::PAGE, ['/pack/sub/index:PDF']],
			[self::PAGE, ['/pack/sub/index:html']],
			[self::PAGE, ['/pack/sub/index:variable']],
			[self::AJAX, ['/pack/sub/index:factory']],
			[self::PANEL, ['/pack/sub/index:panel']],
			[self::AJAX, ['/pack/sub/index:json']],
			[self::PDF, ['/pack/sub/index:pdf']],
			[self::PAGE, ['/pack/sub/index:last']],
		], array_map(fn(array $view) => [$view['kind'], $view['names']], $views));

		$this->assertEquals('app/pack/view/sub/index.v.php:2', $views[0]['place']);

		$this->assertEquals([
			'app/pack/view/sub/index.v.php:17 (nom de vue à écrire en chaîne ou en constante)',
			'app/pack/view/sub/index.v.php:18 (gabarit à écrire en type du paramètre qui suit $data)',
			'app/pack/view/sub/index.v.php:21 (gabarit NeverTemplate à classer dans TEMPLATES)',
			'app/pack/view/sub/index.v.php:22 (gabarit SmartTemplate à classer dans TEMPLATES)',
			'app/pack/view/sub/index.v.php:23 (nom de vue à écrire en chaîne ou en constante)',
			'app/pack/view/sub/index.v.php:24 (gabarit à écrire en type du paramètre qui suit $data)',
			'app/pack/view/sub/index.v.php:25 (gabarit à écrire en type du paramètre qui suit $data)',
		], $unread);

		$this->assertEquals('/ferme/{}/x/{}', self::getAddress('/ferme/{structure@int}/x/{id}'));
		$this->assertEquals('/{}/x', self::getAddress('/@/x'));
		$this->assertEquals('/x@y/z', self::getAddress('/x@y/z'));
		$this->assertEquals('/website/manage:index', self::getAddress('/website/manage?id={id}'));
		$this->assertEquals('/ferme/{}/x', self::getAddress('/ferme/{id}/x?tab=y'));
		$this->assertEquals('/communaute/projets', self::getAddress('/communaute/projets'));
		$this->assertEquals('/', self::getAddress('/'));

	}

	public function testCheck(): void {

		$views = [
			['place' => 'a.v.php:1', 'names' => ['/migrated']],
			['place' => 'a.v.php:2', 'names' => ['/old/{id@int}']],
			['place' => 'a.v.php:3', 'names' => ['/first', '/second']],
			['place' => 'a.v.php:4', 'names' => ['/pack/a:screen']],
			['place' => 'a.v.php:5', 'names' => ['/pack/a:sheet']],
		];

		$pages = ['/migrated' => 'migrée', '/opened' => 'à migrer', '/sheet/{x}' => 'à migrer', '/sheet/{x}/{y}' => 'à migrer'];
		$before = ['/old/{id}' => 1, '/first' => 1, '/opened' => 1, '/sheet/{x}' => 1, '/sheet/{x}/{y}' => 1];
		$screens = ['/pack/a:screen' => ['/opened'], '/pack/a:sheet' => ['/sheet/{x}', '/sheet/{x}/{y}']];

		$new = [...$views, ['place' => 'b.v.php:1', 'names' => ['/new']]];
		$renamed = [...array_slice($views, 0, 1), ['place' => 'a.v.php:2', 'names' => ['/other/{id}']], ...array_slice($views, 2)];
		$locked = [...$views, ['place' => 'b.v.php:1', 'names' => ['/pack/b:locked']]];

		$soil = [...$views, ['place' => 'c.v.php:1', 'names' => ['/pack/c:soil']]];
		$soilScreens = $screens + ['/pack/c:soil' => ['/soil/{id}', '/rotation/{id}']];

		$without = fn(array $list, string ...$keys) => array_diff_key($list, array_flip($keys));

		foreach([
			'tout est déclaré' => [[], [$views, $pages, $before, $screens, []]],
			'page neuve' => [[self::UNKNOWN => ['/new (b.v.php:1)']], [$new, $pages, $before, $screens, []]],
			'page neuve inscrite à migrer' => [[self::WAITING => ['/new (b.v.php:1)']], [$new, $pages + ['/new' => 'à migrer'], $before, $screens, []]],
			'page neuve inscrite à migrer, avec sa raison' => [[], [$new, $pages + ['/new' => 'à migrer'], $before, $screens, ['/new' => 'raison']]],
			'page neuve inscrite à migrer, avec une raison vide' => [[self::REASON => ['/new']], [$new, $pages + ['/new' => 'à migrer'], $before, $screens, ['/new' => '']]],
			'raison d\'une page partie' => [[self::GONE => ['/new (PAGES)'], self::REASON => ['/new']], [$views, $pages + ['/new' => 'à migrer'], $before, $screens, ['/new' => 'raison']]],
			'raison d\'une page de BEFORE' => [[self::REASON => ['/opened']], [$views, $pages, $before, $screens, ['/opened' => 'raison']]],
			'page neuve à deux noms, dont le second inscrit à migrer' => [[self::WAITING => ['/new (b.v.php:1)']], [[...$views, ['place' => 'b.v.php:1', 'names' => ['/new', '/other']]], $pages + ['/other' => 'à migrer'], $before, $screens, []]],
			'page neuve avec une raison, sans être inscrite' => [[self::UNKNOWN => ['/new (b.v.php:1)'], self::REASON => ['/new']], [$new, $pages, $before, $screens, ['/new' => 'raison']]],
			'page neuve migrée' => [[], [$new, $pages + ['/new' => 'migrée'], $before, $screens, []]],
			'raison laissée sur une page migrée' => [[self::REASON => ['/new']], [$new, $pages + ['/new' => 'migrée'], $before, $screens, ['/new' => 'raison']]],
			'page migrée remise à migrer' => [[self::WAITING => ['/migrated (a.v.php:1)']], [$views, ['/migrated' => 'à migrer'] + $pages, $before, $screens, []]],
			'page migrée retirée de PAGES' => [[self::UNKNOWN => ['/migrated (a.v.php:1)']], [$views, $without($pages, '/migrated'), $before, $screens, []]],
			'page de BEFORE migrée, ligne laissée' => [[self::MIGRATED => ['/old/{id}']], [$views, $pages + ['/old/{x}' => 'migrée'], $before, $screens, []]],
			'page de BEFORE migrée, ligne retirée' => [[], [$views, $pages + ['/old/{x}' => 'migrée'], $without($before, '/old/{id}'), $screens, []]],
			'page de BEFORE inscrite à migrer' => [[], [$views, $pages + ['/old/{x}' => 'à migrer'], $before, $screens, []]],
			'page à deux noms migrée sous le second, ligne laissée' => [[self::MIGRATED => ['/first']], [$views, $pages + ['/second' => 'migrée'], $before, $screens, []]],
			'page à deux noms migrée sous le second, ligne retirée' => [[], [$views, $pages + ['/second' => 'migrée'], $without($before, '/first'), $screens, []]],
			'page renommée' => [[self::UNKNOWN => ['/other/{id} (a.v.php:2)'], self::GONE => ['/old/{id} (BEFORE)']], [$renamed, $pages, $before, $screens, []]],
			'page renommée, clé changée' => [[], [$renamed, $pages, ['/other/{id}' => 1] + $without($before, '/old/{id}'), $screens, []]],
			'page migrée renommée' => [[self::UNKNOWN => ['/moved (a.v.php:1)'], self::GONE => ['/migrated (PAGES)']], [[['place' => 'a.v.php:1', 'names' => ['/moved']], ...array_slice($views, 1)], $pages, $before, $screens, []]],
			'écran neuf, non déclaré' => [[self::UNKNOWN => ['/pack/b:locked (b.v.php:1)']], [$locked, $pages, $before, $screens, []]],
			'écran neuf d\'une page de BEFORE' => [[], [$locked, $pages, $before, $screens + ['/pack/b:locked' => ['/old/{id}']], []]],
			'écran neuf d\'une page migrée' => [[], [$locked, $pages, $before, $screens + ['/pack/b:locked' => ['/migrated']], []]],
			'écran neuf de la page à deux noms migrée sous le second' => [[], [$locked, $pages + ['/second' => 'migrée'], $without($before, '/first'), $screens + ['/pack/b:locked' => ['/first']], []]],
			'écran neuf d\'une page neuve' => [[self::UNKNOWN => ['/new (b.v.php:1)']], [[...$new, ['place' => 'b.v.php:2', 'names' => ['/pack/b:locked']]], $pages, $before, $screens + ['/pack/b:locked' => ['/new']], []]],
			'écran d\'une page que rien ne connait' => [[self::ORPHAN => ['/pack/b:locked (b.v.php:1), écran de /never']], [$locked, $pages, $before, $screens + ['/pack/b:locked' => ['/never']], []]],
			'écran déclaré sans page' => [[self::ORPHAN => ['/pack/b:locked (b.v.php:1)']], [$locked, $pages, $before, $screens + ['/pack/b:locked' => []], []]],
			'page d\'un écran à migrer, hors de BEFORE' => [[self::WAITING => ['/pack/a:screen (a.v.php:4), écran de /opened']], [$views, $pages, $without($before, '/opened'), $screens, []]],
			'page dont la vue porte un autre nom, inscrite' => [[self::GONE => ['/soil/{id} (PAGES)']], [$soil, $pages + ['/soil/{id}' => 'à migrer'], $before + ['/pack/c:soil' => 1], $screens, []]],
			'la même, sa vue déclarée avec ses deux adresses' => [[self::NAMED => ['/pack/c:soil (c.v.php:1), à écrire /soil/{id}, /rotation/{id}']], [$soil, $pages + ['/soil/{id}' => 'à migrer'], $before + ['/pack/c:soil' => 1], $soilScreens, []]],
			'la même, la ligne de BEFORE remplacée par les deux adresses' => [[], [$soil, $pages + ['/soil/{id}' => 'à migrer'], $before + ['/soil/{id}' => 1, '/rotation/{id}' => 1], $soilScreens, []]],
			'la même, une adresse migrée et l\'autre oubliée' => [[self::ORPHAN => ['/pack/c:soil (c.v.php:1), écran de /rotation/{id}']], [$soil, $pages + ['/soil/{id}' => 'migrée'], $before, $soilScreens, []]],
			'la même, une ligne de BEFORE donnée à l\'autre' => [[], [$soil, $pages + ['/soil/{id}' => 'migrée'], $before + ['/rotation/{id}' => 1], $soilScreens, []]],
			'la même, ses deux adresses migrées' => [[], [$soil, $pages + ['/soil/{id}' => 'migrée', '/rotation/{id}' => 'migrée'], $before, $soilScreens, []]],
			'vue à deux noms déclarée sous le second, ligne de BEFORE au premier' => [[self::NAMED => ['/edit/{id@int} (c.v.php:1), à écrire /form/{x}']], [[...$views, ['place' => 'c.v.php:1', 'names' => ['/edit/{id@int}', '/pack/c:edit']]], $pages, $before + ['/edit/{id}' => 1], $screens + ['/pack/c:edit' => ['/form/{x}']], []]],
			'vue à deux noms déclarée sous le second, dont le premier est l\'adresse' => [[], [[...$views, ['place' => 'c.v.php:1', 'names' => ['/edit/{id@int}', '/pack/c:edit']]], $pages, $before + ['/edit/{id}' => 1], $screens + ['/pack/c:edit' => ['/edit/{x}']], []]],
			'page neuve migrée à une autre adresse que le nom de sa vue' => [[self::UNKNOWN => ['/pack/c:soil (c.v.php:1)'], self::GONE => ['/soil/{id} (PAGES)']], [$soil, $pages + ['/soil/{id}' => 'migrée'], $before, $screens, []]],
			'une des deux pages d\'un écran migrée, ligne laissée' => [[self::MIGRATED => ['/sheet/{x}']], [$views, ['/sheet/{x}' => 'migrée'] + $pages, $before, $screens, []]],
			'une des deux pages d\'un écran migrée, ligne retirée' => [[], [$views, ['/sheet/{x}' => 'migrée'] + $pages, $without($before, '/sheet/{x}'), $screens, []]],
			'écran disparu' => [[self::GONE => ['/opened (PAGES)', '/opened (BEFORE)'], self::SCREEN => ['/pack/a:screen']], [$without($views, 3), $pages, $before, $screens, []]],
			'copie publiée sans une page de PAGES' => [[], [$without($views, 1, 3), $pages, $before, $screens, [], ['/opened']]],
			'copie publiée, écran dont elle n\'a pas la page' => [[], [$without($locked, 1), $pages, $before, $screens + ['/pack/b:locked' => ['/old/{id}']], [], []]],
			'copie publiée, page neuve' => [[self::UNKNOWN => ['/new (b.v.php:1)']], [$new, $pages, $before, $screens, [], []]],
			'copie publiée, entrée de PAGES qui n\'en est pas retirée' => [[self::GONE => ['/opened (PAGES)']], [$without($views, 1, 3), $pages, $before, $screens, [], []]],
		] as $case => [$expected, $arguments]) {
			$this->assertEquals($expected, array_filter(self::check(...$arguments)), $case);
		}

	}

	public function testPages(): void {

		$states = array_map(fn(array $page) => $page['state'], SocleContradictionSentinelTest::PAGES);

		$removed = \dev\SentinelLib::isExport() ?
			array_keys(array_filter(SocleContradictionSentinelTest::PAGES, fn(array $page) => \dev\SentinelLib::isRemovedByExport($page['page']))) :
			NULL;

		$this->assertEquals([], $this->unread, 'vue que ce test ne sait pas lire : '.implode(' · ', $this->unread));

		foreach(self::check($this->pages, $states, self::BEFORE, self::SCREENS, self::LATER, $removed) as $rule => $errors) {
			$this->assertEquals([], $errors, self::GESTURES[$rule].' : '.implode(' · ', $errors));
		}

	}

	public function testBefore(): void {

		$views = [['names' => ['/a']], ['names' => ['/b/{id@int}', '/c']], ['names' => ['/pack/d:screen']], ['names' => ['/pack/d:locked']]];
		$before = ['/a' => 1, '/b/{id}' => 1, '/d' => 1, '/e/{id}' => 1];

		$this->assertEquals(4, self::countBefore($views, $before, []), 'une page par ligne');
		$this->assertEquals(3, self::countBefore($views, $before, ['/pack/d:screen' => ['/d', '/e/{x}']]), 'une vue à deux adresses compte une fois');
		$this->assertEquals(3, self::countBefore([...$views, ['names' => ['/d', '/e/{x}']]], $before, []), 'une vue qui porte ses deux adresses aussi');
		$this->assertEquals(3, self::countBefore($views, $before, ['/pack/d:screen' => ['/d', '/e/{x}'], '/pack/d:locked' => ['/e/{x}', '/d']]), 'deux écrans des mêmes adresses');
		$this->assertEquals(3, self::countBefore($views, $before, ['/pack/d:locked' => ['/e/{x}'], '/pack/d:screen' => ['/d', '/e/{x}']]), 'un écran d\'une seule des deux adresses, avant');
		$this->assertEquals(3, self::countBefore($views, $before, ['/pack/d:screen' => ['/d', '/e/{x}'], '/pack/d:locked' => ['/e/{x}']]), 'ou après');
		$this->assertEquals(4, self::countBefore($views, $before, ['/pack/d:screen' => ['/d'], '/pack/d:locked' => ['/a', '/b/{x}']]), 'l\'écran de deux pages, qui ont chacune leur vue');

		$count = self::countBefore($this->pages, self::BEFORE, self::SCREENS);

		$this->assertTrue($count <= self::BEFORE_COUNT, 'BEFORE porte '.$count.' pages pour '.self::BEFORE_COUNT.' au plus : une page neuve n\'y entre pas, elle se migre (skill migrer-mobile)');

	}

}
?>
