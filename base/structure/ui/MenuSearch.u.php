<?php
namespace structure;

/**
 * Les mots qui font trouver un écran du menu dans « Chercher une page », sans qu'on les lise, et la phrase qui
 * dit ce qu'on y fait, sous son nom, là où le nom ne suffit pas.
 *
 * Un mot est un mot qu'une personne a tapé pour chercher cet écran, ou qu'elle lit sur l'écran même (onglet,
 * bloc, bouton), sans article ; jamais un synonyme pris au dictionnaire. Il s'écrit au singulier, sauf quand il
 * reprend tel quel ce qu'on a tapé ou lu (« rapprochés », « archives ») : un mot cherché se compare au début d'un
 * mot écrit, donc la forme écrite ne change pas ce qui le trouve. Il se pose sur l'écran
 * où le geste se fait, et ne doit pas faire passer cet écran devant un autre dont le nom dit mieux la chose :
 * le nom d'un écran passe toujours devant un mot (`search\SearchUi::getRank()`). Un mot trop courant pour
 * désigner un écran (faire, créer, ajouter), une faute de frappe ou une donnée d'une structure n'en sont pas.
 *
 * Chaque entrée du menu a sa ligne, à la clé de `MenuUi::getEntry()` : `<menu>` pour un onglet qui mène
 * lui-même quelque part, `<menu>/<catégorie>` pour une sous-entrée. Une entrée sans mot l'écrit, avec sa
 * raison : c'est une décision, pas un oubli. Les outils de l'onglet Ferme ont les leurs à côté de leur nom
 * (`toolbox\ToolUi::getSearchTerms()`). `MenuSearchWordsSentinel` compare ces clés aux entrées que le menu
 * peut rendre, dans les deux sens.
 *
 * Les mots et la phrase nomment le geste, pas le libellé : sous « Livre journal » comme sous « Recettes et
 * dépenses », ils restent vrais. Ils ne dépendent donc d'aucune structure : un univers que le membre n'ouvre pas
 * les reçoit tous, ceux de chacun de ses écrans, pour que sa carte fermée sorte sur ce qu'on y fait
 * (`MenuUi::getClosedUniverses()`), et la phrase reste à l'écran qui s'ouvre.
 */
class MenuSearchUi {

	/**
	 * @return array [entrée => ['terms' => [mot, …], 'text' => phrase ou ''], …]
	 */
	public static function getWords(): array {

		return [
			'planning' => ['terms' => [s("tâche"), s("intervention"), s("récolte"), s("temps de travail"), s("heure"), s("absence"), s("calendrier"), s("semaine"), s("aujourd'hui"), s("à faire"), s("saisir"), s("noter"), s("récolter"), s("feuille d'heures"), s("pointer"), s("pointage")], 'text' => s("Vous notez les tâches de la semaine, les récoltes et le temps de travail.")],
			'cultivation/series' => ['terms' => [s("série"), s("semis"), s("plantation"), s("variété")], 'text' => ''],
			'cultivation/soil' => ['terms' => [s("rotation"), s("assoler"), s("famille")], 'text' => ''],
			'cultivation/seedling' => ['terms' => [s("graine"), s("pépinière"), s("approvisionnement"), s("à acheter"), s("à produire")], 'text' => ''],
			'cultivation/forecast' => ['terms' => [s("objectif"), s("budget"), s("réalisé")], 'text' => ''],
			'cultivation/sequence' => ['terms' => [s("ITK"), s("fiche technique")], 'text' => ''],
			'cultivation/library' => ['terms' => [s("communauté")], 'text' => ''],
			'farm/map' => ['terms' => [s("parcelle"), s("planche"), s("jardin"), s("abri"), s("serre"), s("plein champ"), s("vue satellite")], 'text' => ''],
			// Le nom suffit, et l'écran ne porte aucun mot sûr
			'farm/treatment' => ['terms' => [], 'text' => ''],
			// Un univers fermé se trouve par ses onglets et ses mots, jamais par le nom d'une sous-entrée (`MenuUi::getClosedUniverses()`)
			'farm/toolbox' => ['terms' => [s("boite à outils")], 'text' => ''],
			'analyze-production/working-time' => ['terms' => [s("saisonnalité"), s("productivité"), s("heure travaillée")], 'text' => ''],
			'analyze-production/cultivation' => ['terms' => [s("surface"), s("espèce cultivée")], 'text' => ''],
			'selling/sale' => ['terms' => [s("commande"), s("préparer"), s("devis"), s("bon de livraison"), s("vendre"), s("étiquette de colisage"), s("impayé"), s("règlement")], 'text' => s("Vous suivez chaque commande, du devis à la livraison et au règlement.")],
			'selling/invoice' => ['terms' => [s("facturer"), s("éditer"), s("avoir"), s("impayé"), s("relancer")], 'text' => ''],
			'selling/customer' => ['terms' => [s("fiche client"), s("contact"), s("particulier"), s("professionnel"), s("groupe de clients"), s("cagnotte")], 'text' => ''],
			// Sans mot : aucune structure du relevé du 2026-12-09 n'ouvrait cet écran, aucun mot n'y a été lu
			'selling/wallet' => ['terms' => [], 'text' => ''],
			// Sans mot : aucune structure du relevé du 2026-12-09 n'ouvrait cet écran, aucun mot n'y a été lu
			'selling/pass' => ['terms' => [], 'text' => ''],
			'selling/product' => ['terms' => [s("légume"), s("fruit"), s("panier"), s("prix"), s("tarif"), s("article")], 'text' => ''],
			// Sans mot : aucune structure du relevé du 2026-12-09 n'ouvrait cet écran, aucun mot n'y a été lu
			'selling/basket' => ['terms' => [], 'text' => ''],
			'selling/catalog' => ['terms' => [s("grille tarifaire"), s("rupture")], 'text' => ''],
			// « stock » se trouve par le nom ; « vendu aujourd'hui » ferait sortir Stocks à côté du Planning
			'selling/stock' => ['terms' => [], 'text' => ''],
			'selling/shop' => ['terms' => [s("vendre"), s("drive"), s("mettre en vente")], 'text' => ''],
			// Sans mot : aucune structure du relevé du 2026-12-09 n'ouvrait cet écran, aucun mot n'y a été lu
			'selling/amap' => ['terms' => [], 'text' => ''],
			'selling/market' => ['terms' => [s("marché"), s("encaisser"), s("point de vente"), s("vendre"), s("ticket"), s("TPE"), s("ticket Z"), s("clôturer")], 'text' => ''],
			'communications/website' => ['terms' => [s("site web"), s("formulaire de contact")], 'text' => ''],
			'communications/mailing' => ['terms' => [s("newsletter"), s("campagne"), s("lettre d'information")], 'text' => ''],
			'communications/local' => ['terms' => [s("lieu de vente"), s("circuitscourts.fr")], 'text' => s("Vous choisissez si votre structure parait sur circuitscourts.fr, avec quels lieux de vente, quelles boutiques et quel site internet.")],
			'analyze-commercialisation/sales' => ['terms' => [s("chiffre d'affaires"), s("saisonnalité"), s("statistique")], 'text' => s("Vous comparez vos ventes par année, par produit et par client.")],
			'analyze-commercialisation/report' => ['terms' => [s("coût"), s("valeur ajoutée"), s("rentabilité")], 'text' => s("Vous faites un rapport par culture, avec sa surface, son temps de travail, ses ventes, ses coûts directs et sa valeur ajoutée par heure travaillée.")],
			'analyze-commercialisation/quotation' => ['terms' => [s("mercuriale")], 'text' => ''],
			'invoicing' => ['terms' => [s("PDP"), s("plateforme agréée")], 'text' => ''],
			'proof' => ['terms' => [s("pièce justificative"), s("rapprochés"), s("dossier"), s("déposer")], 'text' => ''],
			'bank' => ['terms' => [s("rapprochement"), s("rapprocher"), s("relevé de banque"), s("opération bancaire"), s("import bancaire"), s("synchronisation"), s("virement"), s("chèque"), s("prélèvement"), s("OFX"), s("lettrage"), s("solde"), s("pointer"), s("pointage")], 'text' => ''],
			'cash' => ['terms' => [s("espèces"), s("fond de caisse")], 'text' => ''],
			'preaccounting' => ['terms' => [s("numéro de compte")], 'text' => s("Vous donnez un numéro de compte à vos produits et un mode de règlement à vos ventes, puis vous téléchargez le fichier FEC de vos ventes.")],
			'accounting/start' => ['terms' => [s("activer")], 'text' => ''],
			'accounting/operations' => ['terms' => [s("écriture"), s("saisie"), s("OD"), s("recette"), s("dépense")], 'text' => ''],
			'accounting/import' => ['terms' => [], 'text' => s("Vous importez en comptabilité vos ventes, vos factures reçues, vos cahiers de caisse et vos opérations bancaires.")],
			// Le nom suffit ; « compte » le ferait sortir devant le plan comptable
			'accounting/book' => ['terms' => [], 'text' => ''],
			// Le nom suffit
			'accounting/balance' => ['terms' => [], 'text' => ''],
			'accounting/assets' => ['terms' => [s("amortissement"), s("amortir"), s("dotation"), s("subvention"), s("acquisition"), s("investissement")], 'text' => ''],
			'accounting/analyze' => ['terms' => [s("clôture"), s("clôturer"), s("bilan"), s("compte de résultat"), s("fichier FEC"), s("déclaration de TVA"), s("CA3"), s("CA12"), s("TVA à payer"), s("affecter le résultat"), s("affectation"), s("archives"), s("SIG"), s("exercice"), s("3310"), s("2033"), s("liasse fiscale")], 'text' => s("Vous préparez vos déclarations de TVA, téléchargez le bilan, le compte de résultat et le FEC, et clôturez l'exercice.")],
			// Le nom et le chemin trouvent déjà « facture électronique »
			'invoicing/sell' => ['terms' => [], 'text' => ''],
			'invoicing/buy' => ['terms' => [s("fournisseur")], 'text' => ''],
			// Le nom suffit
			'invoicing/e-reporting' => ['terms' => [], 'text' => ''],
			'structure/general' => ['terms' => [s("SIRET"), s("raison sociale"), s("forme juridique"), s("siège social"), s("adresse"), s("logo")], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'structure/team' => ['terms' => [], 'text' => ''],
			// L'écran ne porte aucun mot sûr
			'structure/profile' => ['terms' => [], 'text' => ''],
			'structure/vat' => ['terms' => [s("régime"), s("exigibilité"), s("redevable"), s("encaissement"), s("débit"), s("intracommunautaire")], 'text' => ''],
			'structure/features' => ['terms' => [s("ITK"), s("RH"), s("abonnement"), s("caisse mobile"), s("activer")], 'text' => s("Vous activez la production, les itinéraires techniques, le temps de travail, la RH, les cagnottes et les abonnements, et vous voyez les téléphones connectés à la caisse mobile.")],
			// Ses cartes portent leurs mots
			'feature/settings-production' => ['terms' => [], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'feature/settings-amap' => ['terms' => [], 'text' => ''],
			// Ses cartes portent leurs mots
			'feature/settings-commercialisation' => ['terms' => [], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'feature/settings-duty' => ['terms' => [], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'feature/settings-membership' => ['terms' => [], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'feature/settings-form' => ['terms' => [], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'feature/settings-remind' => ['terms' => [], 'text' => ''],
			// Ses cartes portent leurs mots
			'feature/settings-accounting' => ['terms' => [], 'text' => ''],
			'feature/settings-invoicing' => ['terms' => [s("PDP"), s("plateforme agréée"), s("annuaire")], 'text' => ''],
			'data/export' => ['terms' => [s("sauvegarde"), s("CSV")], 'text' => ''],
			'data/import' => ['terms' => [s("CSV")], 'text' => ''],
			// Écran d'une AMAP, où la recherche ne s'ouvre pas
			'data/customers' => ['terms' => [], 'text' => ''],
			'data/api' => ['terms' => [s("API"), s("clé d'API"), s("webhook"), s("application"), s("connecteur"), s("jeton"), s("développeur")], 'text' => s("Vous reliez d'autres logiciels à votre structure par l'API, ses clés et ses webhooks.")],
			// Sans mot : aucune structure du relevé du 2026-12-09 n'ouvrait cet écran, aucun mot n'y a été lu
			'data/yesterday' => ['terms' => [], 'text' => ''],
			'ai' => ['terms' => [s("Claude"), s("ChatGPT"), s("MCP"), s("connecteur")], 'text' => ''],
		];

	}

}
?>
