<?php
namespace preaccounting;

Class PreaccountingUi {

	/** Les règlements sont dans une fenêtre de l'import, où chaque geste laisse la personne. */
	private bool $isPanel = FALSE;

	public function __construct() {

		\Asset::css('preaccounting', 'preaccounting.css');
		\Asset::js('preaccounting', 'preaccounting.js');

	}

	public function setPreaccountingMeta(\StructureTemplate $t, \structure\Structure $eStructure) {

		$t->title = s("Précomptabilité de {value}", $eStructure['name']);
		$t->canonical = \structure\StructureUi::urlConnected('/preaccounting/');

		$t->nav = 'preaccounting';

		$t->mainTitle = \main\DesignUi::getPageHeader(s("Précomptabilité"));

	}


	/**
	 * Au livre des recettes, l'import reporte les ventes, les achats et la caisse dans le livre : il ne
	 * passe aucune écriture que la structure lirait comme telle.
	 */
	public static function getImportTitle(\structure\Structure $eStructure): string {
		return $eStructure['eFinancialYear']->isCashReceipts() ? s("Import dans le livre des recettes") : s("Import en comptabilité");
	}

	public static function getImportPageTitle(\structure\Structure $eStructure): string {

		return $eStructure['eFinancialYear']->isCashReceipts() ?
			s("Import dans le livre des recettes de {value}", $eStructure['name']) :
			s("Import en comptabilité de {value}", $eStructure['name']);

	}

	/** @param string $header La bande de titre de l'écran, `\main\DesignUi::getPageHeader()` ou getMonthHeader() */
	public function setImportMeta(\StructureTemplate $t, \structure\Structure $eStructure, string $header): void {

		$t->title = self::getImportPageTitle($eStructure);
		$t->canonical = \structure\StructureUi::urlFinancialYear(NULL, $eStructure).'/import/ventes:synthese';

		$t->nav = 'accounting';
		$t->subNav = 'import';

		$t->mainTitle = $header;

	}

	/**
	 * Le titre de l'écran d'une source, sans geste : l'import de la source se fait en bas de sa liste,
	 * celui du mois depuis la synthèse.
	 */
	public function getMonthHeader(\structure\Structure $eStructure, string $from): string {

		return \main\DesignUi::getPageHeader(
			self::getImportTitle($eStructure),
			back: self::urlMonth($eStructure, mb_substr($from, 0, 7))
		);

	}

	/**
	 * En dessous de ce nombre, poser le compte de chaque produit à la main reste un geste raisonnable ;
	 * au-delà, c'est le paramétrage par catégorie qui fait le travail.
	 */
	const PRODUCTS_MAX_MANUAL = 10;

	/** En dessous de ce nombre, le compte de chaque produit suffit : le paramétrage par catégorie ne se propose pas. */
	const PRODUCTS_MIN_PROFILE = 5;

	/**
	 * L'écran quand rien n'a été paramétré : l'import n'a aucun compte à donner aux articles vendus.
	 *
	 * ⚠️ Il s'ajoute à l'écran et ne le remplace pas : une structure peut avoir posé ses comptes article
	 * par article, auquel cas l'import marche et l'affiche n'annonce qu'un raccourci qu'elle n'a pas pris.
	 * Il passe en revanche après les états vides, qui, eux, interrompent : dire à une structure qui n'a
	 * rien vendu qu'il lui manque des comptes la ferait paramétrer avant d'en avoir l'usage.
	 *
	 * Le second geste ne s'offre qu'aux petits catalogues, où il tient : la phrase compte les produits
	 * plutôt que d'annoncer « quelques-uns », parce que c'est le nombre qui rend la proposition
	 * crédible ou absurde.
	 */
	public function getMissingProfileAccounts(\structure\Structure $eStructure, int $productsActive, ?string $type = NULL, ?string $from = NULL): string {

		if($productsActive < self::PRODUCTS_MIN_PROFILE) {
			return '';
		}

		$content = '<p>'.s("Paramétrez un numéro de compte par catégorie de produits pour que vos ventes soient prêtes à être importées dès le rapprochement bancaire.").'</p>';

		$buttons = '<a href="/company/configuration:updatePreaccounting?id='.$eStructure['id'].self::getOriginArguments($type, $from).'" class="btn '.(($type === NULL) ? 'btn-outline-primary' : 'btn-primary').'">'.s("Paramétrer maintenant").'</a>';

		if($productsActive < self::PRODUCTS_MAX_MANUAL and $eStructure->canSelling()) {

			$content .= '<p>'.s("Vous avez <b>{value}</b> produits : vous pouvez aussi donner à chacun son numéro de compte directement.", $productsActive).'</p>';

			$buttons .= '<a href="'.\structure\StructureUi::urlSellingProductsAll($eStructure).'" class="btn btn-outline-primary">'.s("Voir mes produits").'</a>';

		}

		$title = s("Les numéros de compte pour les catégories de vos produits ne sont pas paramétrés");

		// Entre la frise et les mois, l'affiche entière repousserait ce qui est à faire
		if($type === NULL) {
			return '<div class="util-block-todo"><h4>'.$title.'</h4>'.$content.'<div class="flex-buttons">'.$buttons.'</div></div>';
		}

		return \main\DesignUi::getStartPoster(
			title: $title,
			content: $content,
			buttons: $buttons
		);

	}

	/**
	 * Ce qu'un écran de l'import ajoute à un lien sortant pour qu'on y revienne.
	 *
	 * La source de la liste et son mois voyagent avec l'origine : sans eux le retour se ferait sur la
	 * synthèse, et l'utilisateur perdrait la liste qu'il était en train de traiter. Le mois seul ramène à la
	 * grille, ce mois ouvert.
	 */
	public static function getOriginArguments(?string $type, ?string $from): string {

		$arguments = '&origin=preaccounting';

		if($type !== NULL and $from !== NULL) {
			$arguments .= '&originType='.$type;
		}

		if($from !== NULL) {
			$arguments .= '&originFrom='.$from;
		}

		return $arguments;

	}

	/**
	 * Les comptes que les opérations de cagnotte prennent dans les réglages de la structure.
	 *
	 * @param $isPanel depuis une fenêtre de l'import, qui se relit et montre ce qui reste
	 * @param $propertiesProposed `SaleAccountLib::proposeWalletAccounts()`
	 */
	public function getWalletAccountsForm(\selling\Configuration $eConfiguration, bool $isPanel = FALSE, array $propertiesProposed = []): string {

		if($eConfiguration->canWrite() === FALSE) {
			return '<p>'.s("Seule une personne qui gère la structure peut choisir les numéros de compte des cagnottes.").'</p>';
		}

		$form = new \util\FormUi();

		$h = $form->openAjax('/selling/configuration:doUpdateWalletAccounts', ['id' => 'configuration-update-wallet', 'autocomplete' => 'off'] + ($isPanel ? ['data-ajax-origin' => 'panel'] : []));

			$h .= $form->hidden('id', $eConfiguration);
			$h .= $form->hidden('walletHasAccounts', TRUE);
			$h .= $form->dynamicGroups($eConfiguration, ['walletCustomerAccountNumber', 'walletGiftVoucherAccountNumber'], array_fill_keys($propertiesProposed, function(\PropertyDescriber $d) {
				$d->after = '<span class="import-task-proposed badge badge-accounting">'.s("Proposé").'</span>';
			}));
			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return $h;

	}

	/**
	 * L'écran quand il n'y a rien à importer : ce qui bloque, et le geste qui le débloque.
	 *
	 * Il oriente et ne tient pas la file : aucune de ces cinq situations n'affiche de nombre. Un état
	 * d'objet — « en brouillon », « pas rapprochés » — n'en est pas un, il dit ce qu'est la chose.
	 */
	public function getEmpty(\structure\Structure $eStructure, array $emptyReason): string {

		[$title, $content, $buttons] = match($emptyReason['reason']) {
			\preaccounting\ResumeLib::EMPTY_CASH_DRAFT => $this->getEmptyCashDraft($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_BANK_UNRECONCILED => $this->getEmptyBankUnreconciled($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_BANK_NO_MOVEMENT => $this->getEmptyBankNoMovement($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_NO_TRACE => $this->getEmptyNoTrace($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_NO_ACTIVITY => $this->getEmptyNoActivity($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_OTHER_YEAR => $this->getEmptyOtherYear($eStructure, $emptyReason),
			\preaccounting\ResumeLib::EMPTY_NOTHING => $this->getEmptyNothing($eStructure),
		};

		return \main\DesignUi::getStartPoster(
			title: $title,
			content: $content,
			buttons: $buttons
		);

	}

	/**
	 * ⚠️ « Encore » est duratif ici — il veut dire « toujours », et reste vrai qu'un cahier n'ait
	 * jamais été validé ou qu'il ait été rouvert. Ne pas l'aligner sur le cas bancaire, qui l'a perdu
	 * parce qu'il y était inchoatif et présumait une première fois.
	 */
	private function getEmptyCashDraft(\structure\Structure $eStructure, array $emptyReason): array {

		if($emptyReason['eRegister']->empty()) {

			return [
				s("Vos cahiers de caisse ne sont pas validés"),
				'',
				'<a href="'.\structure\StructureUi::urlCash(eStructure: $eStructure).'" class="btn btn-primary">'.s("Voir mes cahiers de caisse").'</a>',
			];

		}

		// Le mois seul suffit tant que l'exercice tient dans une année civile. Trente exercices du parc
		// sont à cheval, dont huit de plus de douze mois : là, le mois seul ne désigne rien.
		$eFinancialYear = $eStructure['eFinancialYear'];
		$overlaps = $eFinancialYear->overlapsYears();

		$month = \util\DateUi::getMonthName((int)mb_substr($emptyReason['month'], 5, 2))
			.($overlaps ? ' '.mb_substr($emptyReason['month'], 0, 4) : '');
		$url = \structure\StructureUi::urlCash($emptyReason['eRegister'], $eStructure).'&month='.$emptyReason['month'];

		return [
			$emptyReason['single']
				? s("Il reste des opérations à valider en {month} dans votre cahier de caisse", ['month' => $month])
				: s("Votre cahier de caisse a des opérations à valider depuis {month}", ['month' => $month]),
			'',
			// Le bouton nomme le mois où il mène, y compris quand la phrase dit « depuis » : c'est le
			// plus ancien dans les deux cas, et c'est lui qui débloque l'import au plus tôt.
			'<a href="'.$url.'" class="btn btn-primary">'.s("Ouvrir le cahier de {month}", ['month' => $month]).'</a>',
		];

	}

	private function getEmptyBankUnreconciled(\structure\Structure $eStructure, array $emptyReason): array {

		$buttons = '<a href="'.\structure\StructureUi::urlBankOperations($eStructure).'" class="btn btn-primary">'.s("Rapprocher mes opérations").'</a>';

		// Le second bouton ne se rend que si un mois échu porte des règlements sans trace : l'écran
		// voisin refuse un mois nul, absent du sommaire ou non échu, et le lien mènerait à une erreur.
		if($emptyReason['pendingMonth'] !== NULL) {

			$buttons .= '<a href="'.\structure\StructureUi::urlBase($eStructure).'/import/ventes:regulariser?month='.$emptyReason['pendingMonth'].'" class="btn btn-outline-primary">'.s("Voir les règlements à traiter").'</a>';

			$content = '<p>';
				$content .= s("Les <b>règlements à traiter</b> sont ceux de vos ventes qui ne sont ni rapprochés d'une opération bancaire ni importés dans un cahier de caisse.");
				$content .= '<br />';
				$content .= ($eStructure['eFinancialYear']->isCashReceipts() ? s("Une fois les règlements rapprochés avec vos opérations bancaires, vous pourrez importer vos ventes et les paiements directement dans le livre des recettes.") : s("Une fois les règlements rapprochés avec vos opérations bancaires, vous pourrez importer vos ventes et les paiements directement en comptabilité."));
			$content .= '<p>';

		} else {

			$content = '<p>';
				$content .= ($eStructure['eFinancialYear']->isCashReceipts() ? s("Une fois les règlements rapprochés avec vos opérations bancaires, vous pourrez importer vos ventes et les paiements directement dans le livre des recettes.") : s("Une fois les règlements rapprochés avec vos opérations bancaires, vous pourrez importer vos ventes et les paiements directement en comptabilité."));
			$content .= '<p>';

		}

		return [s("Vos opérations bancaires ne sont pas rapprochées"), $content, $buttons];

	}

	private function getEmptyBankNoMovement(\structure\Structure $eStructure, array $emptyReason): array {

		return [
			s("Votre compte bancaire ne contient aucun mouvement"),
			// « A bien été établie » et non « est faite » : la phrase affirme un événement passé, ce que
			// le discriminant prouve, et ne revendique pas une connexion encore valide, que le geste ne
			// demande pas. Sans adverbe non plus : « aucun mouvement n'en est encore arrivé » serait
			// faux d'une structure qui en a eu et les a supprimés.
			'<p>'.($eStructure['eFinancialYear']->isCashReceipts() ? s("Une connexion bancaire a bien été établie, mais ce compte ne contient aucun mouvement à rapprocher. Sans mouvement, rien ne peut entrer dans le livre.") : s("Une connexion bancaire a bien été établie, mais ce compte ne contient aucun mouvement à rapprocher. Sans mouvement, rien ne peut entrer en comptabilité.")).'</p>',
			'<a href="'.\structure\StructureUi::urlConnected('/banque/imports:import', $eStructure).'&id='.$emptyReason['eBankAccount']['id'].'" class="btn btn-primary">'.s("Importer un relevé bancaire").'</a>'
			.'<a href="'.\structure\StructureUi::urlBankOperations($eStructure).'" class="btn btn-outline-primary">'.s("Voir mon compte bancaire").'</a>',
		];

	}

	/**
	 * Sans compte bancaire, la trace qui manque est un compte ou un cahier. Avec un compte qui n'a encore
	 * aucune opération, ce sont ses opérations, et proposer d'ajouter un compte serait faux.
	 *
	 * Les gestes portent le vocabulaire de leur destination et non celui de l'étape suivante : on ajoute
	 * un compte bancaire avant de le connecter, on configure un cahier avant de l'ouvrir. Promettre le
	 * second pas en sautant le premier ferait arriver l'utilisateur sur un écran dont le titre ne reprend
	 * pas le mot du bouton.
	 */
	private function getEmptyNoTrace(\structure\Structure $eStructure, array $emptyReason): array {

		$eBankAccount = $emptyReason['eBankAccount'];
		$gestures = [];

		if($eBankAccount->empty()) {

			$title = s("Ajoutez un compte bancaire ou un cahier de caisse");
			$content = '<p>'.($eStructure['eFinancialYear']->isCashReceipts() ? s("Au livre des recettes, vos ventes entrent au moment de leur règlement, rapproché d'une opération bancaire ou importé dans un cahier de caisse.") : s("En comptabilité de trésorerie, vos ventes entrent en comptabilité au moment de leur règlement, rapproché d'une opération bancaire ou importé dans un cahier de caisse.")).'</p>';

			if($eStructure['canCreateBankAccount']) {
				$gestures[] = [\structure\StructureUi::urlBankOperations($eStructure), s("Ajouter un compte bancaire")];
			}

			// Voir ses cahiers ne demande que la lecture de la comptabilité, déjà exigée par cet écran.
			if($eStructure['hasRegister']) {
				$gestures[] = [\structure\StructureUi::urlCash(eStructure: $eStructure), s("Voir mes cahiers de caisse")];
			} else if($eStructure['canCreateRegister']) {
				$gestures[] = [\structure\StructureUi::urlCash(eStructure: $eStructure), s("Configurer mon cahier de caisse")];
			}

		} else {

			$title = s("Il manque vos opérations bancaires");
			$content = '<p>'.s("Votre compte bancaire n'a encore aucune opération, vous ne pouvez donc rapprocher aucun règlement de vos ventes.").'</p>';

			if($eBankAccount['canImport']) {
				$gestures[] = [\structure\StructureUi::urlConnected('/banque/imports:import', $eStructure).'&id='.$eBankAccount['id'], s("Importer un relevé bancaire")];
			}

			if($eBankAccount['canConnect']) {
				$gestures[] = [\structure\StructureUi::urlConnected('/bank/account:connect', $eStructure).'&id='.$eBankAccount['id'], s("Connecter mon compte bancaire")];
			}

		}

		// Les gestes sont rangés par ordre d'importance et chacun dépend d'un droit : le premier qui reste
		// est le geste de l'état vide, plein, les autres en contour.
		$buttons = '';

		foreach($gestures as $position => [$url, $label]) {
			$buttons .= '<a href="'.$url.'" class="btn '.($position === 0 ? 'btn-primary' : 'btn-outline-primary').'">'.$label.'</a>';
		}

		return [
			$title,
			$content,
			$buttons,
		];

	}

	/**
	 * Le constat se conditionne comme le bouton : dire « aucune vente » à une structure qui vend
	 * serait le même mensonge que lui proposer d'en créer une.
	 */
	private function getEmptyNoActivity(\structure\Structure $eStructure, array $emptyReason): array {

		// À l'engagement, la vente n'attend pas son règlement : la phrase de la trésorerie, qui passe par
		// le rapprochement, n'y décrirait pas son chemin. Celle-ci reprend la page d'aide sur la TVA à
		// l'engagement.
		if($emptyReason['accrual']) {

			$content = s("En comptabilité à l'engagement, une facture entre dans votre livre-journal à sa date, puis est lettrée automatiquement avec son paiement. Une vente sans facture y entre à sa date de livraison, une fois son mois terminé.");

		} else {

			$content = s("Rapprochez les encaissements de vos ventes avec <linkCashflow>vos opérations bancaires</linkCashflow> ou importez-les dans <linkCash>vos cahiers de caisse</linkCash>, puis importez vos ventes, factures et opérations de caisse en comptabilité.", [
				// Les aides et non le chemin à la main : `urlBase()` pose la barre de tête, et sans elle
				// le lien est relatif, donc résolu contre la balise `<base>` du document et non contre
				// la racine du site.
				'linkCashflow' => '<a href="'.\structure\StructureUi::urlBankOperations($eStructure).'">',
				'linkCash' => '<a href="'.\structure\StructureUi::urlCash(eStructure: $eStructure).'">',
			]);

		}

		// La page importe aussi les factures reçues : une structure à la plateforme agréée qui ne vend pas
		// dans le produit arrive ici avant sa première facture, et son geste est celui des achats
		if($eStructure->conf(\structure\Feature::class)['hasPdp']) {
			$buttons = '<a href="'.\structure\StructureUi::urlInvoicingBuy($eStructure).'" class="btn btn-primary">'.s("Voir mes factures d'achat").'</a>';
			$buttons .= '<a href="'.\structure\StructureUi::urlSellingSales($eStructure).'" class="btn btn-outline-primary">'.s("Créer ma première vente").'</a>';
		} else {
			$buttons = '<a href="'.\structure\StructureUi::urlSellingSales($eStructure).'" class="btn btn-primary">'.s("Créer ma première vente").'</a>';
		}

		return [
			($eStructure['eFinancialYear']->isCashReceipts() ? s("Rien à importer sur cette année") : s("Rien à importer sur cet exercice")),
			'<p>'.$content.'</p>',
			$buttons,
		];

	}

	/**
	 * Le travail est à un exercice de là, sur un exercice que personne n'a choisi de regarder : le
	 * produit ouvre le plus récent. Le suivant n'est donc pas une action mais un changement de point
	 * de vue, et le produit sait déjà en changer — `?financialYear` est ce que lit loadFinancialYear().
	 */
	private function getEmptyOtherYear(\structure\Structure $eStructure, array $emptyReason): array {

		$eFinancialYear = $emptyReason['eFinancialYearElsewhere'];
		$url = \structure\StructureUi::urlBase($eStructure).'/import/ventes:synthese?financialYear='.$eFinancialYear['id'];

		return [
			($eStructure['eFinancialYear']->isCashReceipts() ? s("Rien à importer sur l'année {year}", ['year' => \financialYear\FinancialYearUi::getYear($eStructure['eFinancialYear'])]) : s("Rien à importer sur l'exercice {year}", ['year' => \financialYear\FinancialYearUi::getYear($eStructure['eFinancialYear'])])),
			'',
			'<a href="'.$url.'" class="btn btn-primary">'.($eFinancialYear->isCashReceipts() ? s("Voir l'année {year}", ['year' => \financialYear\FinancialYearUi::getYear($eFinancialYear)]) : s("Voir l'exercice {year}", ['year' => \financialYear\FinancialYearUi::getYear($eFinancialYear)])).'</a>',
		];

	}

	/**
	 * De l'activité, mais rien d'importable sur aucun exercice : il n'y a pas de geste à proposer, et
	 * lui en donner un l'enverrait travailler pour rien. L'absence de bouton est la réponse, pas un
	 * oubli.
	 */
	private function getEmptyNothing(\structure\Structure $eStructure): array {

		if($eStructure['eFinancialYear']->isCashReceipts()) {
			return [
				s("Rien à importer sur cette année"),
				'<p>'.s("Vos ventes et vos règlements sont bien là, mais aucun n'est éligible à l'import sur cette année.").'</p>',
				'',
			];
		}

		return [
			s("Rien à importer sur cet exercice"),
			'<p>'.s("Vos ventes et vos règlements sont bien là, mais aucun n'est éligible à l'import sur cet exercice.").'</p>',
			'',
		];

	}

	/**
	 * La valeur des ventes d'un client déclaré en autoconsommation vient du point de clôture, jamais de l'import,
	 * qui n'écrit de leurs règlements que la contrepartie.
	 */
	public function getSelfConsumptionInfo(\structure\Structure $eStructure): string {

		$eFinancialYear = $eStructure['eFinancialYear'];
		$year = \financialYear\FinancialYearUi::getYear($eFinancialYear);

		$content = s("Les règlements de vos clients en autoconsommation sont importés sur leur compte de contrepartie, et non en vente. Vous saisissez la valeur de leurs ventes à la clôture de l'exercice.").' ';
		$content .= '<a href="'.\financialYear\ClosingSelfConsumptionUi::url($eStructure, $eFinancialYear).'">'.s("Voir l'autoconsommation de {year}", ['year' => $year]).'</a>';

		$h = \main\DesignUi::getCallout('info', $content);

		return $h;

	}

	/**
	 * L'adresse des règlements sans trace d'un mois.
	 *
	 * ⚠️ Le message de succès se passe ici et non en le concaténant : l'adresse porte déjà une requête,
	 * et un appelant qui y ajoutait « ?success=… » écrivait un second point d'interrogation. Le mois
	 * devenait « 2026-07?success=… » et l'écran rendait une 404.
	 *
	 * ⚠️ La valeur est encodée : elle porte un antislash, que rien ne garantit de retrouver intact
	 * après un en-tête `Location`. C'est la forme que `http_build_query()` produit partout ailleurs.
	 */
	public static function getPendingUrl(\structure\Structure $eStructure, string $month): string {

		return \structure\StructureUi::urlBase($eStructure).'/import/ventes:regulariser?month='.rawurlencode($month);

	}

	/**
	 * L'écran des règlements sans trace : une ligne par vente ou facture, avec le geste qui la règle
	 * selon son mode de règlement. Le cahier de caisse quand le mode en a un, la banque quand le
	 * mode passe par elle, et rien à proposer sinon.
	 */
	public function pending(\structure\Structure $eStructure, array $summary, string $month, \Collection $cPayment, \Collection $cSale, \Collection $cRegister, \Collection $cPaymentBySale): string {

		$h = '<div class="util-block-info mb-2">';
			$h .= s("Ces ventes ou factures n'ont pas de règlement, ou leur règlement n'est ni dans un cahier de caisse ni rapproché d'une opération bancaire.");
		$h .= '</div>';

		$h .= '<div class="util-card preaccounting-timeline">';

			$h .= '<div class="preaccounting-timeline-header">';
				$h .= '<h4>'.($eStructure['eFinancialYear']->isCashReceipts() ? s("Année {value}", $eStructure['eFinancialYear']->getLabel()) : s("Exercice {value}", $eStructure['eFinancialYear']->getLabel())).'</h4>';
			$h .= '</div>';

			$h .= '<div class="util-overflow-xs">';
				$h .= '<div class="util-timeline">';

					foreach($summary['months'] as $eMonth) {

						$name = mb_ucfirst(\util\DateUi::getMonthName((int)mb_substr($eMonth['date'], 5, 2), type: 'short'));
						$classes = ['util-timeline-month'];

						if($month === $eMonth['date']) {
							$classes[] = 'util-timeline-selected';
						}

						if($eMonth['pending']['count'] > 0) {
							$classes[] = 'preaccounting-import-timeline-pending';
							$h .= '<a href="'.self::getPendingUrl($eStructure, $eMonth['date']).'" class="'.implode(' ', $classes).'">';
								$h .= '<small>'.$name.'</small><b>'.$eMonth['pending']['count'].'</b>';
							$h .= '</a>';
						} else {
							$classes[] = 'util-timeline-none';
							$h .= '<span class="'.implode(' ', $classes).'"><small>'.$name.'</small><b>–</b></span>';
						}

					}

				$h .= '</div>';
			$h .= '</div>';

		$h .= '</div>';

		if($cPayment->empty() and $cSale->empty()) {
			$h .= \main\DesignUi::getCallout('info', s("Rien à traiter sur cette période."));
			return $h;
		}

		$h .= $this->getPendingTable($eStructure, $month, $cPayment, $cSale, $cRegister, $cPaymentBySale);

		return $h;

	}

	/**
	 * Une ligne par vente ou facture, avec le geste qui la règle, et celui qui les écarte toutes.
	 *
	 * @param $type la sorte des pièces quand la liste est celle d'une fenêtre de l'import, où chaque geste laisse la
	 * personne ; NULL sur l'écran qui les montre toutes
	 * @param $canIgnoreAll faux quand la fenêtre montre d'autres pièces de la même sorte, que « Tout ignorer » emporterait
	 */
	public function getPendingTable(\structure\Structure $eStructure, string $month, \Collection $cPayment, \Collection $cSale, \Collection $cRegister, \Collection $cPaymentBySale, ?string $type = NULL, bool $canIgnoreAll = TRUE): string {

		$this->isPanel = ($type !== NULL);

		$registerByMethod = [];
		foreach($cRegister as $eRegister) {
			$registerByMethod[$eRegister['paymentMethod']['id']] = $eRegister;
		}

		$rows = [];

		foreach($cPayment as $ePayment) {
			$rows[] = ['date' => $ePayment['paidAt'], 'canIgnore' => $ePayment->canWrite(), 'html' => $this->getPendingPayment($eStructure, $ePayment, $registerByMethod, $month)];
		}

		foreach($cSale as $eSale) {
			$ePayment = $cPaymentBySale->offsetExists($eSale['id']) ? $cPaymentBySale[$eSale['id']] : new \payment\Payment();
			$rows[] = ['date' => $eSale['deliveredAt'], 'canIgnore' => $eSale->canWrite(), 'html' => $this->getPendingSale($eStructure, $eSale, $ePayment, $month)];
		}

		usort($rows, fn($a, $b) => strcmp($a['date'], $b['date']));

		$h = '';

		// Une seule ligne s'écarte par son menu, que n'a pas toujours une personne qui tient la comptabilité : le geste de
		// la liste ne lui demande que ce droit
		if($canIgnoreAll and $eStructure->canManageAccounting() and (count($rows) > 1 or array_any($rows, fn($row) => $row['canIgnore'] === FALSE))) {

			if(count($rows) > 1) {
				$label = s("Tout ignorer");
			} else if($cSale->notEmpty()) {
				$label = s("Ignorer cette vente");
			} else {
				$label = s("Ignorer ce règlement");
			}

			$h .= '<div class="preaccounting-pending-batch">';
				$h .= '<a data-ajax="'.\structure\StructureUi::urlConnected('/preaccounting/sale:doIgnoreAccountingAll', $eStructure).'"'.$this->getPendingOrigin().' post-month="'.$month.'"'.(($type !== NULL) ? ' post-type="'.$type.'"' : '').' data-confirm="'.p("La ligne affichée ne vous sera plus proposée. Continuer ?", "Les {value} lignes affichées ne vous seront plus proposées. Continuer ?", $cPayment->count() + $cSale->count()).'" class="btn btn-outline-primary">'.$label.'</a>';
			$h .= '</div>';

		}

		// En cartes jusqu'à 991 px : les sept colonnes et leurs deux gestes ne tiennent pas sur une tablette
		$h .= '<table class="preaccounting-pending util-table-stack util-table-stack-md-down util-table-stack-bands util-list-cards util-list-cards-spaced">';
			$h .= '<thead><tr>';
				$h .= '<th>'.s("Date").'</th>';
				$h .= '<th>'.s("Vente / facture").'</th>';
				$h .= '<th>'.s("Client").'</th>';
				$h .= '<th>'.s("Réglé par").'</th>';
				$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '<th></th>';
				$h .= '<th></th>';
			$h .= '</tr></thead>';
			$h .= '<tbody>';
				foreach($rows as $row) {
					$h .= $row['html'];
				}
			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	private function getPendingOrigin(): string {

		return $this->isPanel ? ' data-ajax-origin="panel"' : '';

	}

	/** @return array{0: string, 1: \selling\Customer, 2: ?string} le lien vers la pièce, son client et le nom de la pièce */
	public function getPaymentReference(\structure\Structure $eStructure, \payment\Payment $ePayment): array {

		return match($ePayment['source']) {

			\payment\Payment::INVOICE => [
				\selling\InvoiceUi::link($ePayment['invoice']),
				$ePayment['invoice']['customer'],
				s("Facture"),
			],

			\payment\Payment::SALE => [
				$eStructure->canSelling() ? \selling\SaleUi::link($ePayment['sale']) : $ePayment['sale']['document'],
				$ePayment['sale']->getAccountingCustomer(),
				s("Vente"),
			],

			\payment\Payment::WALLET => [
				$eStructure->canSelling() ?
					'<a href="'.\selling\CustomerUi::url($ePayment['wallet']['customer']).'?tab=wallet" class="btn btn-sm btn-outline-number">'.s("Cagnotte").'</a>' :
					s("Cagnotte"),
				$ePayment['wallet']['customer'],
				NULL,
			],

			\payment\Payment::INVOICING => [
				\invoicing\InvoicingUi::link($ePayment['invoicing']),
				new \selling\Customer(),
				s("Facture"),
			],

		};

	}

	private function getPendingPayment(\structure\Structure $eStructure, \payment\Payment $ePayment, array $registerByMethod, string $month): string {

		$eMethod = $ePayment['method'];
		$eRegister = $registerByMethod[$eMethod['id']] ?? new \cash\Register();

		// Les quatre sources de payment aboutissent ici : le filtre de getPendingPayments() n'en
		// écarte aucune. Une cagnotte n'a ni vente ni facture, une facture électronique porte un
		// tiers et non un client.
		// Une vente et une facture ne se distinguent que par leur numéro, que la carte du téléphone rend sans l'en-tête
		// de sa colonne : elle le nomme.
		[$reference, $eCustomer, $document] = $this->getPaymentReference($eStructure, $ePayment);

		$isBankReconciliable = self::isBankReconciliable($eMethod);

		// Espèces, chèque ou carte SumUp sans cahier ouvert pour ce moyen : cet encaissement ne paraîtra sur aucun relevé
		// tant qu'il n'est pas déposé, seul un cahier de caisse peut le reprendre
		$isRegisterMissing = (
			$eRegister->empty() and
			$isBankReconciliable === FALSE and
			$eStructure['cPaymentMethod']->offsetExists($eMethod['id'])
		);

		$h = '<tr class="util-table-row-open">';
			$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($ePayment['paidAt']).'</td>';
			// Une facture électronique porte un tiers et non un client : dans la carte, son numéro nomme le rang
			$h .= '<td'.($eCustomer->empty() ? ' class="util-list-subject"' : '').(($document !== NULL) ? ' data-label="'.$document.'"' : '').'>'.$reference.'</td>';
			$h .= '<td'.($eCustomer->notEmpty() ? ' class="util-list-subject text-break">'.encode($eCustomer->getName()) : '>').'</td>';
			// Le nom vient du règlement : voir la note de `CashflowUi::getPendingPaymentHeader()`, une
			// méthode retirée de la structure rend un élément vide.
			$h .= '<td class="util-table-stack-muted">';
				$h .= encode($ePayment['methodName']);
				if($isRegisterMissing) {
					$h .= '<div class="util-annotation">'.s("Aucun cahier de caisse").'</div>';
				}
			$h .= '</td>';
			$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($ePayment['amountIncludingVat']).'</td>';
			$h .= '<td class="util-table-stack-below preaccounting-pending-actions">';

				if($eRegister->notEmpty()) {

					// Un cahier sans numéro de compte reprend le paiement mais ne l'importera jamais
					$isConfigured = ($eStructure['eFinancialYear']->isCashReceipts() or ($eRegister['accountNumber'] !== NULL and $eRegister['hasAccounts']));

					// Le solde initial fixe le point de départ du cahier, et `CashLib::create()` refuse toute
					// écriture tant qu'il manque : le geste à proposer est de le saisir, pas d'importer.
					if($eRegister->isInitialized() === FALSE) {
						$h .= '<a href="'.\structure\StructureUi::urlCash($eRegister, $eStructure).'" class="btn btn-sm btn-outline-primary">'.s("Saisir le solde initial").'</a>';
					} else if($eRegister->isFedByPartner()) {
						// Un cahier relié n'importe un règlement que par sa transaction, qui se rapproche depuis le cahier
						$h .= '<a href="'.\structure\StructureUi::urlCash($eRegister, $eStructure).'" class="btn btn-xs btn-outline-primary btn-wrap">'.\cash\RegisterUi::getName($eRegister).'</a>';
					} else if($isConfigured) {
						// Le cahier reprend le règlement par son id, quelle que soit sa source : les cinq
						// branches de SuggestionLib::getWaiting() partent toutes de payment\Payment.
						$cashSource = match($ePayment['source']) {
							\payment\Payment::SALE => \cash\Cash::SELL_SALE,
							\payment\Payment::INVOICE => \cash\Cash::SELL_INVOICE,
							\payment\Payment::INVOICING => \cash\Cash::INVOICING,
							\payment\Payment::WALLET => \cash\Cash::WALLET,
						};

						$h .= s("Importer dans");
						$h .= ' <a data-ajax="'.\structure\StructureUi::urlConnected('/cash/suggestion:doImport', $eStructure).'"'.($this->isPanel ? $this->getPendingOrigin() : ' post-origin="pending"').' post-id="'.$eRegister['id'].'" post-source="'.$cashSource.'" post-reference="'.$ePayment['id'].'" data-confirm="'.s("Confirmez l'import de {value} dans ce cahier de caisse ?", \util\TextUi::money($ePayment['amountIncludingVat'])).'" class="btn btn-xs btn-outline-primary btn-wrap">'.\cash\RegisterUi::getName($eRegister).'</a>';
					} else {
						$h .= '<a href="'.\structure\StructureUi::urlConnected('/cash/register:update', $eStructure).'&id='.$eRegister['id'].'&origin=preaccounting" class="btn btn-sm btn-outline-primary">'.s("Choisir le numéro de compte").'</a>';
					}

				} else if($isBankReconciliable) {

					$h .= $this->getReconciliateLink($eStructure, $ePayment, $ePayment['amountIncludingVat'], $ePayment['paidAt'], $month);

				} else if($isRegisterMissing) {

					// Le moyen part dans l'URL pour que le formulaire s'ouvre sur celui de la ligne
					$h .= '<a href="'.\structure\StructureUi::urlConnected('/cash/register:create', $eStructure).'&paymentMethod='.$eMethod['id'].'" class="btn btn-sm btn-outline-primary">'.s("Créer un cahier de caisse").'</a>';

				}

			$h .= '</td>';
			$h .= $this->getIgnoreActions(
				$eStructure,
				'doIgnoreAccounting',
				$ePayment['id'],
				s("Ignorer ce règlement"),
				s("Ce règlement ne vous sera plus proposé. Continuer ?"),
				$eCustomer,
				canIgnore: $ePayment->canWrite()
			);
		$h .= '</tr>';

		return $h;

	}


	/**
	 * Les deux façons d'écarter une ligne, réunies sous une roue, dans leurs cellules : la ligne elle-même,
	 * ou son client pour de bon. Au téléphone, le rang ouvre ce menu et le glissé découvre la première.
	 *
	 * Certains clients ne passeront jamais par la comptabilité de {siteName} : une plateforme qui
	 * reverse par relevé mensuel, un compte technique. Les ignorer ligne à ligne chaque mois n'a pas
	 * de fin, puisque leurs ventes suivantes reviendront.
	 *
	 * $selfConsumption s'ouvre là où la ligne a une destination. Une vente déclarée en autoconsommation
	 * entre au relevé du point de clôture du même nom. Fermé par défaut : un appelant nouveau ne propose
	 * pas ce geste tant qu'il n'a pas prouvé où sa ligne repart.
	 *
	 * Écarter une ligne demande le droit de l'écrire, que tenir la comptabilité ne donne pas : sans aucun geste
	 * permis, il n'y a pas de roue.
	 */
	private function getIgnoreActions(\structure\Structure $eStructure, string $action, int $id, string $label, string $confirm, \selling\Customer $eCustomer, bool $canIgnore, bool $selfConsumption = FALSE): string {

		$title = '';
		$items = '';

		$ignore = 'data-ajax="'.\structure\StructureUi::urlConnected('/preaccounting/sale:'.$action, $eStructure).'"'.$this->getPendingOrigin().' post-id="'.$id.'" data-confirm="'.$confirm.'"';

		if($canIgnore) {
			$items .= '<a '.$ignore.' class="dropdown-item">'.$label.'</a>';
		}

		if($eCustomer->notEmpty() and $eStructure->canWriteSelling() and $eCustomer->acceptAccountingIgnore()) {

			$items .= '<a data-ajax="'.\structure\StructureUi::urlConnected('/preaccounting/sale:doIgnoreCustomerAccounting', $eStructure).'"'.$this->getPendingOrigin().' post-id="'.$eCustomer['id'].'" data-confirm="'.s("Plus aucune vente ni aucun règlement de {value} ne vous sera proposé, y compris à l'avenir. Continuer ?", encode($eCustomer->getName())).'" class="dropdown-item">'.s("Toujours ignorer ce client").'</a>';

			if($selfConsumption) {

				// Le titre pose une question, les entrées y répondent, et le trait sépare deux natures
				// de réponse : écarter de la comptabilité d'un côté, comptabiliser autrement de l'autre.
				// La question ne se pose que là où la seconde nature existe.
				$title = ($eStructure['eFinancialYear']->isCashReceipts() ? s("Comment les inscrire au livre ?") : s("Comment comptabiliser ?"));

				$items .= '<div class="dropdown-divider"></div>';

				$declare = s("Déclarer {value} en autoconsommation", encode($eCustomer->getName()));

				if($eStructure->canManage()) {

					// Sans « never », la navigation ajax ne rejoue pas le fragment et la fiche s'ouvre en haut.
					$items .= '<a href="/selling/customer:update?id='.$eCustomer['id'].'#selfConsumption" data-ajax-navigation="never" class="dropdown-item">'.$declare.'</a>';

				} else {

					$items .= '<a class="dropdown-item disabled"><div class="util-item-label">'.$declare.'</div><div class="util-item-more">'.s("Vous n'avez pas les droits pour le faire").'</div></a>';

				}

			}

		}

		if($items === '') {
			return '<td></td>';
		}

		// Le plateau précède la dernière cellule du bureau, qui garde le retrait du bord
		$h = $canIgnore ? \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('x-lg', s("Ignorer"), 'primary', $ignore)) : '';
		$h .= '<td class="text-end util-table-stack-action">'.\main\DesignUi::getGear($items, $title, 'btn-sm', rowMenu: TRUE).'</td>';

		return $h;

	}

	/**
	 * Un virement n'arrive que par le relevé, une carte aussi faute de cahier dédié : ces deux-là se
	 * rapprochent en banque. Les espèces, les chèques et la carte SumUp, encaissée sur un compte SumUp
	 * avant d'être versée, passent par un cahier de caisse.
	 *
	 * Posé ici parce que les deux listes de l'écran le demandent, et qu'un partage écrit deux fois
	 * finirait par ne plus dire la même chose des deux côtés.
	 */
	private static function isBankReconciliable(\payment\Method $eMethod): bool {

		return (
			$eMethod->notEmpty() and
			in_array($eMethod['fqn'], array_merge(\payment\MethodLib::BANK, \payment\MethodLib::CARDS)) and
			$eMethod['fqn'] !== \payment\MethodLib::SUMUP_CARD
		);

	}

	/**
	 * Le lien qui ouvre les mouvements bancaires sur le règlement à rapprocher.
	 *
	 * Le règlement voyage avec la recherche : la liste des opérations devient alors un choix, et le
	 * rapprochement qui suit rendra l'utilisateur au mois qu'il régularise.
	 *
	 * ⚠️ Le montant et la date se passent en argument plutôt que de se lire sur le règlement : une
	 * vente sans trace en porte un qui n'a ni l'un ni l'autre, l'encaissement n'ayant jamais eu lieu.
	 * C'est alors la vente qui les donne, et la fenêtre de trente jours s'ouvre autour de sa livraison.
	 */
	private function getReconciliateLink(\structure\Structure $eStructure, \payment\Payment $ePayment, ?float $amount, string $date, string $month): string {

		// Un règlement de vente encaissé peut l'avoir été en plusieurs virements : le panneau qui s'ouvre
		// depuis lui en coche plusieurs, là où la liste des opérations n'en rapproche qu'une. Il exige le
		// droit d'écrire le règlement, qu'un rôle de comptabilité sans administration n'a pas.
		if($ePayment->canWrite() and $ePayment->acceptReconciliateSplit()) {
			return '<a href="'.\structure\StructureUi::urlConnected('/bank/reconciliation:createForPayment', $eStructure).'&payment='.$ePayment['id'].'&origin='.($this->isPanel ? 'import' : 'pending').'&month='.$month.'" class="btn btn-sm btn-outline-primary">'.s("Rapprocher le paiement").'</a>';
		}

		$url = \structure\StructureUi::urlBankOperations($eStructure)
			.'?status=waiting&type=credit'
			.'&amount='.$amount.'&margin=1'
			.'&periodStart='.date('Y-m-d', strtotime($date.' - 30 days'))
			.'&periodEnd='.date('Y-m-d', strtotime($date.' + 30 days'))
			.'&payment='.$ePayment['id'].'&month='.$month;

		return '<a href="'.$url.'" class="btn btn-sm btn-outline-primary">'.s("Rapprocher le paiement").'</a>';

	}

	/**
	 * ⚠️ « Aucun règlement » ne se dit que lorsqu'il n'y en a vraiment aucun. Une vente sans trace en
	 * porte le plus souvent un, annoncé et jamais encaissé, qui nomme son moyen de paiement : le taire
	 * faisait redemander une information que le produit avait déjà, et envoyait vers une saisie là où
	 * le geste attendu est un rapprochement.
	 */
	private function getPendingSale(\structure\Structure $eStructure, \selling\Sale $eSale, \payment\Payment $ePayment, string $month): string {

		$h = '<tr class="util-table-row-open">';
			$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($eSale['deliveredAt']).'</td>';
			$h .= '<td data-label="'.s("Vente").'">'.($eStructure->canSelling() ? \selling\SaleUi::link($eSale) : $eSale['document']).'</td>';
			$h .= '<td class="util-list-subject text-break">'.encode($eSale['customer']->getName()).'</td>';
			$h .= '<td class="util-table-stack-muted">';
				// Sur le règlement et non sur sa méthode : celle-ci est vide dès qu'elle a été retirée de
				// la structure, et la ligne annoncerait « aucun règlement » là où il y en a un.
				if($ePayment->notEmpty()) {
					$h .= encode($ePayment['methodName']);
				} else {
					$h .= '<span class="color-muted">'.s("Aucun règlement").'</span>';
				}
			$h .= '</td>';
			$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eSale['priceIncludingVat']).'</td>';
			$h .= '<td class="util-table-stack-below preaccounting-pending-actions">';

				if($ePayment->notEmpty() and self::isBankReconciliable($ePayment['method'])) {
					$h .= $this->getReconciliateLink($eStructure, $ePayment, $eSale['priceIncludingVat'], $eSale['deliveredAt'], $month);
				} else if($eStructure->canSelling()) {

					// La fiche de la vente dit pourquoi son règlement ne se change pas, ou à qui le demander
					$url = ($this->isPanel and $eSale->canWrite() and $eSale->acceptUpdatePayment()) ?
						'/selling/sale:updatePayment?id='.$eSale['id'].'&origin=import' :
						\selling\SaleUi::url($eSale);

					$h .= '<a href="'.$url.'" class="btn btn-sm btn-outline-primary">'.s("Renseigner le règlement").'</a>';

				}

			$h .= '</td>';
			$h .= $this->getIgnoreActions(
				$eStructure,
				'doIgnoreSaleAccounting',
				$eSale['id'],
				s("Ignorer cette vente"),
				s("Ignorer cette vente ? Elle ne vous sera plus proposée."),
				$eSale['customer'],
				canIgnore: $eSale->canWrite(),
				selfConsumption: TRUE
			);
		$h .= '</tr>';

		return $h;

	}

	/**
	 * L'écran d'import d'une source pour un mois.
	 *
	 * @param string $month AAAA-MM
	 * @param \financialYear\FinancialYear $eFinancialYear L'exercice du mois, sans quoi l'écran s'ouvre dans l'exercice consulté
	 */
	public static function urlSource(\structure\Structure $eStructure, string $month, array $source, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): string {

		// Les factures reçues ont leur propre écran : leurs lignes demandent un compte que rien ne tient d'avance
		if($source['type'] === ResumeLib::SOURCE_PURCHASE) {
			$url = \structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure).'/import/achats?from='.$month.'-01';
		} else if($source['type'] === 'bank') {
			$url = BankUi::url($eStructure, $month, $eFinancialYear);
		} else {
			$url = \structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure).'/import/ventes?type='.$source['type'].'&from='.$month.'-01';
		}

		if($source['eRegister']->notEmpty()) {
			$url .= '&register='.$source['eRegister']['id'];
		}

		return $url;

	}

	public function getSourceName(array $source): string {

		return match($source['type']) {
			// Une seule ligne pour les deux stades de la facture de vente : getImportSummary() n'émet
			// pas de source `invoicing`. Les noms ne changent pas avec la tenue : « émises » et « reçues »
			// ne se lisent que l'un en face de l'autre.
			'invoice' => s("Factures émises"),
			'sale' => s("Ventes sans facture"),
			ResumeLib::SOURCE_PURCHASE => s("Factures reçues"),
			'wallet' => s("Opérations de cagnotte"),
			'bank' => s("Opérations bancaires"),
			'cash' => \cash\RegisterUi::getName($source['eRegister']),
		};

	}

	public function getMonthName(string $date, bool $ucfirst = TRUE): string {

		$month = \util\DateUi::getMonthName((int)mb_substr($date, 5, 2));

		return s("{month} {year}", [
			'month' => $ucfirst ? ucfirst($month) : $month,
			'year' => mb_substr($date, 0, 4),
		]);

	}

	/**
	 * La synthèse de l'import, un mois ouvert. Elle ne montre que les mois d'un exercice : `$eFinancialYear` quand ce mois
	 * peut être dans un autre que celui affiché.
	 */
	public static function urlMonth(\structure\Structure $eStructure, string $month, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear(), ?string $success = NULL): string {

		$url = $eFinancialYear->empty() ? \structure\StructureUi::urlBase($eStructure) : \structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure);

		$url .= '/import/ventes:synthese?month='.rawurlencode($month);

		if($success !== NULL) {
			$url .= '&success='.rawurlencode($success);
		}

		return $url;

	}

	public static function urlSummary(\structure\Structure $eStructure): string {

		return \structure\StructureUi::urlBase($eStructure).'/import/ventes:synthese';

	}
	
	public function getCheckSteps(\financialYear\FinancialYear $eFinancialYear, int $nAccountToCheck, int $nPaymentToCheck, int $nMissingRegisterAndWallet, string $tab, string $checkType, string $url, \Search $search, bool $hasPaymentCheck): string {

		\Asset::css('preaccounting', 'step.css');

		$steps = [
			[
				'position' => 1,
				'number' => $nAccountToCheck,
				'tab' => 'product',
				'title' => s("Produits"),
				'description' => s("Associez un numéro de compte à vos produits et articles"),
				'class' => $eFinancialYear->isCashReceipts() ? 'disabled' : '',
			],
		];

		if($checkType !== 'fec' or $hasPaymentCheck) {

			$steps[] = [
				'position' => 2,
				'number' => ($checkType === 'fec' ? $nPaymentToCheck : $nMissingRegisterAndWallet),
				'tab' => 'payment',
				'title' => ($checkType === 'fec' ? s("Modes de règlement") : s("Numéros de compte")),
				'description' => ($checkType === 'fec' ? s("Renseignez les modes de règlement des ventes et factures") : s("Paramétrez les numéros de compte de vos cahiers et cagnotte")),
				'class' => '',
			];

		}

		$h = '<div class="step-process mb-2">';

			foreach($steps as $step) {

				$attributes = [
					'href' => $url.'&tab='.$step['tab'].'&from='.$search->get('from').'&to='.$search->get('to').(get_exists('importType') ? '&importType='.GET('importType') : ''),
					'class' => 'step '.($tab === $step['tab'] ? 'selected' : '').' '.$step['class']
				];

		    $h .= '<a '.attrs($attributes).'>';

				$h .= '<div class="step-header">';

					$h .= '<span class="step-number">';
						$h .= $step['position'];
					$h .= '</span>';

					$h .= '<div class="step-main">';

					$h .= '<div class="step-title">';
						$h .= $step['title'];

						if($step['number'] === 0) {
							$h .= ' '.\Asset::icon('check-lg', ['class' => 'color-success font-xl']);
						} else {
							$h .= \main\DesignUi::getCounter($step['number'], 'solid', class: 'ml-1');
						}

					$h .= '</div>';

					$h .= '<div class="step-value">';

					$h .= '</div>';

				$h .= '</div>';

		      $h .= '</div>';

			    $h .= '<p class="step-desc hide-sm-down">';
			      $h .= $step['description'];
			    $h .= '</p>';

			  $h .= '</a>';

			}

			$h .= '<a class="step '.($tab === 'export' ? 'selected' : '').'" href="'.$url.'&tab=export&from='.$search->get('from').'&to='.$search->get('to').(get_exists('importType') ? '&importType='.encode(GET('importType')) : '').'">';
				$h .= '<div class="step-header">';
					$h .= '<span class="step-number">'.(count($steps) + 1).'</span>';
					$h .= '<div class="step-main">';
						$h .= '<div class="step-title">'.($checkType === 'import' ? s("Importer les opérations") : s("Export", ['fec' => '<span class="badge badge-primary">FEC</span>'])).'</div>';
						$h .= '<div class="step-value"></div>';
					$h .= '</div>';
				$h .= '</div>';
				$h .= '<p class="step-desc">';
					if($checkType === 'import') {
						$h .= s("Générez les écritures dans votre livre-journal");
					} else {
						$h .= s("Téléchargez votre fichier FEC");
					}
				$h .= '</p>';
			$h .= '</a>';

		$h .= '</div>';

		return $h;
	}

	public function getSearchFec(\structure\Structure $eStructure, \Search $search): string {

		$h = '<div class="util-block-search">';

			$form = new \util\FormUi();
			$url = LIME_REQUEST_PATH.'?type='.GET('type').'&from='.GET('from').'&to='.GET('to');

			$h .= $form->openAjax($url, ['method' => 'get', 'class' => 'util-search util-search-3']);

				$h .= $form->hidden('structure', $eStructure['id']);

				if($search->has('cRegister') and $search->get('cRegister')->count() > 0) {
					$values = [[
						'label' => s("Factures"),
						'values' => [
							'hasInvoice' => s("Ventes facturées"),
							'noInvoice' => s("Ventes livrées non facturées")
						]
					]];
					$values[] = [
						'label' => s("Cahiers de caisse"),
						'values' => $search->get('cRegister')->makeArray(function($e, &$key) {
							$key = $e['id'];
							return $e['accountNumber'] !== NULL ?
							s("{name}, numéro de compte {class}", ['name' => \cash\RegisterUi::getMethodsText($e), 'class' => $e['accountNumber']]) :
							s("{name}", ['name' => \cash\RegisterUi::getMethodsText($e)]);
						})
					];
					$h .= $form->searchField($form->select('filter', $values, $search->get('filter'), ['placeholder' => s("Toutes les ventes livrées"), 'group' => TRUE]), s("Origine des ventes"));

				} else {

					$h .= $form->searchField($form->select('filter', ['hasInvoice' => s("Ventes facturées"), 'noInvoice' => s("Ventes livrées non facturées")], $search->get('filter'), ['placeholder' => s("Toutes les ventes livrées")]), s("Ventes"));

				}

				$h .= $form->searchField($form->dynamicField(new \journal\Operation(['accountNumber' => $search->get('accountNumber')]), 'accountNumber', function($d) use($form, $eStructure) {
					// classPrefixes se lit en POST : il n'arrive au serveur que par le corps de la
					// requête, que l'autocomplétion remplit avec le seul autocompleteBody.
					// Réécrit en entier, autocompleteBody passant par __set.
					$d->autocompleteBody = ($d->autocompleteBody ?? []) + [
						'classPrefixes' => array_merge(
							[
								\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS,
								\account\AccountSetting::CHARGE_ACCOUNT_CLASS,
								\account\AccountSetting::VAT_CLASS,
								\account\AccountSetting::FINANCIAL_GENERAL_CLASS,
							],
							\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES,
							\account\AccountSetting::WAITING_ACCOUNT_CLASSES
						),
						// Champ de recherche : les écritures déjà passées gardent leur compte après sa désactivation
						'withInactive' => 1,
					];
					$d->autocompleteDefault = function() {
						return \account\AccountLib::askByClass(GET('accountNumber'));
					};
					$d->autocompleteUrl = function(\util\FormUi $form, $e) use ($eStructure) {
						if($eStructure->empty()) {
							$eStructure = $e['structure'];
						}
						return \structure\StructureUi::urlConnected('/account/:query', $eStructure);
					};
				}), s("Numéro de compte"));

				$h .= $form->searchField($form->dynamicField(new \selling\Invoice(['structure' => $eStructure, 'customer' => $search->get('customer')]), 'customer'), s("Client"));

				$values = $search->get('cMethod')->makeArray(function($e, &$key) {
					$key = $e['id'];
					return ($e['id'] === SaleLib::MARKET_PAYMENT_METHOD_FAKE_ID) ? \payment\MethodUi::getCashRegisterText() : $e['name'];
				});
				$h .= $form->searchField($form->select('method', $values, $search->get('method')), s("Mode de règlement"));

				if($search->get('hasCounterpartChoice')) {

					$values = [
						[
							'label' => s("Compte d'attente personnalisé {waitingAccount} + n° client", ['waitingAccount' => \account\AccountSetting::WAITING_ACCOUNT_SUBCLASS]),
							'value' => \account\AccountSetting::WAITING_ACCOUNT_SUBCLASS,
						],
						[
							'label' => s("Compte client personnalisé {clientAccount} + n° client", ['clientAccount' => \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS]),
							'value' => \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS,
						],
					];
					$h .= $form->searchField($form->select('counterpart', $values, $search->get('counterpart'), ['required' => TRUE]).\util\FormUi::info(s("Contrepartie retenue pour les ventes et factures hors cahier de caisse qui n'en ont pas déjà une.")), s("Contrepartie"));

				}

				$h .= '<div>';
					$h .= $form->submit(s("Valider"));
				$h .= '</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	public function payments(\structure\Structure $eStructure, \Collection $cInvoice, \Collection $cSale, \Collection $cPaymentMethod, \Search $search): string {

		\Asset::css('selling', 'sale.css');

		$form = new \util\FormUi();

		$h = '<div class="mb-2">';
			$h .= $form->openUrl(LIME_REQUEST, ['id' => 'preaccounting-payment-customer']);
				$h .= $form->dynamicField(new \selling\Invoice(['structure' => $eStructure, 'customer' => $search->get('customer')]), 'customer');
			$h .= $form->close();
		$h .= '</div>';

		if($cInvoice->empty() and $cSale->empty()) {
			return $h.\main\DesignUi::getCallout('info', s("Toutes les factures et ventes ont un mode de règlement renseigné."));
		}

		$h .= '<table class="tr-even" data-batch="#batch-accounting-payment">';

			$h .= '<thead>';

				$h .= '<tr>';

					$h .= '<th class="text-center">';
						$h .= '<input type="checkbox" class="batch-all batch-all-group" batch-type="payment" onclick="Preaccounting.toggleGroupSelection(this)"/>';
					$h .= '</th>';
					$h .= '<th class="td-min-content">#</th>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th>'.s("Client").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					$h .= '<th>'.s("Mode de règlement").'</th>';
					$h .= '<th>'.s("État").'</th>';
				$h .= '</tr>';

			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cInvoice as $eInvoice) {

					$h .= '<tr>';

						$h .= '<td class="td-checkbox">';
							$h .= '<input type="checkbox" name="batch[]" batch-type="payment" data-batch="accept-invoice" value="'.$eInvoice['id'].'" oninput="Preaccounting.changeSelection(this)"/>';
						$h .= '</td>';

						$h .= '<td class="td-min-content">';
							$h .= '<a href="'.\selling\InvoiceUi::url($eInvoice).'" class="btn btn-outline-number">'.encode($eInvoice['number']).'</a></td>';
						$h .= '</td>';

						$h .= '<td>';
							$h .= \util\DateUi::numeric($eInvoice['date'], \util\DateUi::DATE);
						$h .= '</td>';

						$h .= '<td class="sale-item-name">';
							$h .= encode($eInvoice['customer']->getName());
							if($eInvoice['customer']->notEmpty()) {
								$h .= '<div class="util-annotation">';
									$h .= \selling\CustomerUi::getCategory($eInvoice['customer']);
								$h .= '</div>';
							}
						$h .= '</td>';

						$h .= '<td class="t-highlight sale-item-price text-end">';
							$h .= \selling\SaleUi::getTotal($eInvoice);
						$h .= '</td>';

						$h .= '<td>';
							$h .= '<a href="/selling/invoice:updatePayment?id='.$eInvoice['id'].'" class="btn btn-sm btn-outline-primary">'.s("Choisir").'</a>';
						$h .= '</td>';

						$h .= '<td class="sale-item-status">';
							$h .= \selling\InvoiceUi::getStatusBadge($eInvoice);
						$h .= '</td>';

					$h .= '</tr>';

				}

				foreach($cSale as $eSale) {

					$h .= '<tr>';

						$h .= '<td class="td-checkbox">';
							$h .= '<input type="checkbox" name="batch[]" batch-type="payment" data-batch="accept-sale" value="'.$eSale['id'].'" oninput="Preaccounting.changeSelection(this)"/>';
						$h .= '</td>';

						$h .= '<td class="td-min-content">';
							$h .= '<a href="/vente/'.$eSale['id'].'" class="btn btn-outline-number">'.encode($eSale['document']).'</a></td>';
						$h .= '</td>';

						$h .= '<td>';
							$h .= \util\DateUi::numeric($eSale['deliveredAt'], \util\DateUi::DATE);
						$h .= '</td>';

						$h .= '<td class="sale-item-name">';
							$h .= encode($eSale['customer']->getName());
							if($eSale['customer']->notEmpty()) {
								$h .= '<div class="util-annotation">';
									$h .= \selling\CustomerUi::getCategory($eSale['customer']);
								$h .= '</div>';
							}
						$h .= '</td>';

						$h .= '<td class="t-highlight sale-item-price text-end">';
							$h .= \selling\SaleUi::getTotal($eSale);
						$h .= '</td>';

						$h .= '<td>';
							$h .= '<a href="/selling/sale:updatePayment?id='.$eSale['id'].'" class="btn btn-sm btn-outline-primary">'.s("Choisir").'</a>';
						$h .= '</td>';

						$h .= '<td class="sale-item-status">';
							$h .= \selling\SaleUi::getStatusBadge($eSale);
						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		$h .= $this->getBatchPayments($cPaymentMethod);

		return $h;

	}

	public function getBatchPayments(\Collection $cPaymentMethod): string {

		$menu = '';

		$menu .= '<a data-dropdown="top-start" class="batch-payment-method batch-item" data-batch-test="accept-invoice" data-batch-not-contains="hide" >';
			$menu .= \Asset::icon('cash-coin');
			$menu .= '<span style="letter-spacing: -0.2px">'.s("Choisir un mode de règlement").'</span>';
		$menu .= '</a>';

		$menu .= '<div class="dropdown-list">';

			$menu .= '<div class="dropdown-title">'.s("Mode de règlement").'</div>';
			foreach($cPaymentMethod as $ePaymentMethod) {
				if($ePaymentMethod['online'] === FALSE) {
					$menu .= '<a data-ajax-submit="/selling/invoice:doUpdatePaymentNotPaidCollection" data-ajax-target="#batch-accounting-payment-form" post-for="preaccounting" post-payment-method="'.$ePaymentMethod['id'].'" class="dropdown-item">'.\payment\MethodUi::getName($ePaymentMethod).'</a>';
				}
			}

		$menu .= '</div>';

		$menu .= '<a data-dropdown="top-start" class="batch-payment-method batch-item" data-batch-test="accept-sale" data-batch-not-contains="hide" >';
			$menu .= \Asset::icon('cash-coin');
			$menu .= '<span style="letter-spacing: -0.2px">'.s("Choisir un mode de règlement").'</span>';
		$menu .= '</a>';

		$menu .= '<div class="dropdown-list">';

			$menu .= '<div class="dropdown-title">'.s("Mode de règlement").'</div>';
			foreach($cPaymentMethod as $ePaymentMethod) {
				if($ePaymentMethod['online'] === FALSE) {
					$menu .= '<a data-ajax-submit="/selling/sale:doUpdatePaymentNotPaidCollection" data-ajax-target="#batch-accounting-payment-form" post-for="preaccounting" post-payment-method="'.$ePaymentMethod['id'].'" class="dropdown-item">'.\payment\MethodUi::getName($ePaymentMethod).'</a>';
				}
			}

		$menu .= '</div>';

		return \util\BatchUi::group('batch-accounting-payment', $menu, title: s("Pour les paiements sélectionnés"));

	}

	/**
	 * @param bool $withReferents La colonne « Vu dans ». Elle se demande et ne se devine pas : le
	 *                            second appelant est l'onglet « Articles » de la précomptabilité
	 *                            (`:1527`), dont les articles viennent de `ItemLib::getForAccountingCheck()`
	 *                            et ne portent aucun objet d'origine — la lire y levait.
	 */
	public function items(\structure\Structure $eStructure, \Collection $c, string $type, \cash\Register $eRegister = new \cash\Register(), ?string $from = NULL, bool $withReferents = FALSE): string {

		$itemType = match($type) {
			'invoicing' => 'line',
			'cash' => 'cash-item',
			default => 'item',
		};
		$h = '<table class="tr-even" data-batch="#batch-accounting-'.$itemType.'">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th class="text-center">';
						$h .= '<input type="checkbox" class="batch-all batch-all-group" batch-type="'.$itemType.'" onclick="Preaccounting.toggleGroupSelection(this)"/>';
					$h .= '</th>';
					$h .= '<th>'.s("Article vendu").'</th>';

					if($withReferents) {
						$h .= '<th>'.s("Vu dans").'</th>';
					}

					$h .= '<th>'.s("Numéro de compte").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($c as $e) {

					$value = match($type) {
						'invoicing' => $e['id'],
						default => $e['name'],
					};

					$h .= '<tr>';
						$h .= '<td class="td-checkbox">';
							$h .= '<label>';
								$h .= '<input type="checkbox" name="batch[]" value="'.encode($value).'" batch-type="'.$itemType.'" oninput="Preaccounting.changeSelection(this)"/>';
							$h .= '</label>';
						$h .= '</td>';

						$h .= '<td class="product-item-name">';
							$h .= encode($e['name']);
						$h .= '</td>';

						if($withReferents) {
							$h .= '<td>'.$this->getReferents($e['cReferent']).'</td>';
						}

						$h .= '<td>';
							$url = match($type) {
								'invoicing' => 	\structure\StructureUi::urlConnected('/invoicing/line:updateAccountNumber', $eStructure).'&ids[]='.$e['id'],
								'cash' => self::getCashAccountUrl($eStructure, $eRegister, $from).'&ids[]='.urlencode($e['name']),
								default => '/selling/item:updateAccountNumber?structure='.$eStructure['id'].'&ids[]='.urlencode($e['name']),
							};
							// Même source d'état que la route qui écrit : un exercice clos n'offre pas le geste.
							//
							// L'exercice absent le garde, lui. Le second appelant est l'onglet « Articles »
							// de la précomptabilité, qui n'exige aucun exercice comptable : y lire l'état
							// d'un exercice inexistant retirerait le bouton d'un écran que la comptabilité
							// ne gouverne pas.
							if($eStructure['eFinancialYear']->empty() or $eStructure['eFinancialYear']->acceptAccountingWrite()) {
								$h .= '<a href="'.$url.'" class="btn btn-sm btn-outline-primary">'.s("Définir").'</a>';
							}
						$h .= '</td>';

					$h .= '</tr>';
				}

			$h .= '</tbody>';

		$h .= '</table>';

		$h .= $this->getBatch($eStructure, $itemType, $eRegister, $from);

		return $h;

	}

	/** Au-delà, le rang dit un nombre plutôt que des noms : 41 pastilles ne sont pas une réponse. */
	const REFERENTS_NAMED = 3;

	/**
	 * Les objets d'où le rang vient : les premiers nommés et cliquables, le reste compté.
	 *
	 * ⚠️ Un seul rendu pour les cinq colonnes — factures, factures électroniques, ventes, cahier,
	 * cagnottes. Deux colonnes du même nom qui ne se comportent pas pareil sont pires que deux noms,
	 * et c'est ce que l'harmonisation vient corriger.
	 *
	 * ⚠️ L'espèce se lit sur **chaque objet** et non sur le rang : une ligne de cagnotte peut mêler
	 * une vente et une facture, et un rang n'a donc pas d'espèce unique. C'est elle qui choisit l'URL.
	 *
	 * ⚠️ Le mot du reste suit ce que le reste contient. `p()` et non `s()` : au seuil de trois, un
	 * rang de quatre objets rend « + 1 autre », singulier atteignable. Le décompte est
	 * `count - REFERENTS_NAMED`, jamais `count` — l'erreur d'indice ne se voit pas sur les petits
	 * rangs.
	 */
	public function getReferents(\Collection $cElement): string {

		if($cElement->empty()) {
			return '';
		}

		$h = '';
		$rank = 0;
		$speciesRemaining = [];

		foreach($cElement as $eElement) {

			if($rank < self::REFERENTS_NAMED) {

				$h .= '<div class="sale-accounts-invoice">'.$this->getReferentLink($eElement).'</div>';
				$rank++;

				continue;

			}

			// ⚠️ Les espèces se comptent sur **le reste**, pas sur le rang : c'est le reste que la
			// phrase nomme. Prises sur le rang entier, une facture nommée et trois ventes restantes
			// rendaient « + 3 autres ventes et factures » — mot faux, et l'accord du `s()` mixte
			// reposait sur un N ≥ 2 que ce calcul ne garantissait plus.
			$speciesRemaining[\preaccounting\ResumeLib::getReferentSpecies($eElement)] = TRUE;

		}

		$remaining = $cElement->count() - self::REFERENTS_NAMED;

		if($remaining > 0) {
			$h .= '<span class="color-muted">'.$this->getReferentsRemaining($remaining, array_keys($speciesRemaining)).'</span>';
		}

		return $h;

	}

	/** Le nom et le lien d'un objet d'origine, selon son espèce. */
	private function getReferentLink(\Element $eElement): string {

		if($eElement instanceof \invoicing\Invoicing) {

			$name = \invoicing\InvoicingUi::getShortName($eElement);
			$url = \invoicing\InvoicingUi::url($eElement);

		} else if($eElement instanceof \selling\Invoice) {

			// getNumber() plutôt que la colonne brute : 314 factures du parc sur 30 072 n'ont pas de
			// numéro, et une ancre sans texte est inatteignable.
			$name = \selling\InvoiceUi::getNumber($eElement);
			$url = \selling\InvoiceUi::url($eElement);

		} else {

			$name = s("Vente n°{value}", $eElement['document']);
			$url = \selling\SaleUi::url($eElement);

		}

		// L'ancre ne s'ouvre que si l'objet se lit : un document masqué mènerait à un 404 sans un mot.
		return $eElement->assertRead()
			? '<a href="'.$url.'" class="btn btn-sm btn-outline-number">'.$name.'</a>'
			: '<span>'.$name.'</span>';

	}

	/** Le mot du reste, qui suit ce que le reste contient. */
	private function getReferentsRemaining(int $remaining, array $species): string {

		if(count($species) > 1) {
			// Un reste mixte porte au moins un objet de chaque espèce, donc N ≥ 2 : pas de singulier
			// à prévoir, d'où `s()`. L'énumération est celle que le produit emploie déjà.
			return s("+ {value} autres ventes et factures", $remaining);
		}

		if(first($species) === 'sale') {
			return p("+ {value} autre vente", "+ {value} autres ventes", $remaining);
		}

		return p("+ {value} autre facture", "+ {value} autres factures", $remaining);

	}

	public static function getCashAccountUrl(\structure\Structure $eStructure, \cash\Register $eRegister, ?string $from): string {

		return \structure\StructureUi::urlConnected('/preaccounting/sale:updateCashAccounts', $eStructure)
			.'&register='.$eRegister['id'].'&from='.$from;

	}

	public function getCategories(\structure\Structure $eStructure, \Collection $cCategory, array $products, int $toVerifyItems, \Search $search): string {

		$tab = \session\SessionLib::get('preAccountingProductTab');
		if($tab instanceof \product\Category) {
			$tab = ($tab['id'] ?? NULL);
		}
		$h = '';

		$cCategory->filter(fn($e) => ($products[$e['id']] ?? 0) > 0);

		if(str_contains(LIME_REQUEST, '/importer')) {
			$url = \structure\StructureUi::urlFinancialYear(NULL, $eStructure).'/importer:verifier';
		} else {
			$url = \structure\StructureUi::urlConnected('/preaccounting/');
		}
		$url .= '&type=product&from='.$search->get('from').'&to='.$search->get('to');

		$h .= '<div class="tabs tabs-h tabs-h-fold">';
			$h .= '<div class="tabs-item">';

				foreach($cCategory as $eCategory) {

					if(($products[$eCategory['id']] ?? 0) > 0) {
						$h .= '<a href="'.$url.'&productTab='.$eCategory['id'].'" class="tab-item '.($eCategory['id'] === $tab ? 'selected' : '').'" >'.encode($eCategory['name']).' '.\main\DesignUi::getCounter($products[$eCategory['id']] ?? 0, 'solid').'</a>';
					}

				}

				$uncategorized = ($products[0] ?? 0);

				if($uncategorized > 0) {

					$h .= '<a href="'.$url.'&productTab=0" data-ajax-method="get" class="tab-item '.(NULL === $tab ? 'selected' : '').'" data-step="product" data-tab="0">'.s("Non catégorisé").' '.\main\DesignUi::getCounter($uncategorized, 'solid').'</a>';

				}

				if($toVerifyItems > 0) {
					$h .= '<a href="'.$url.'&productTab=items" data-ajax-method="get" class="tab-item '.($tab === 'items' ? 'selected' : '').'" data-step="product" data-tab="items">'.s("Articles").' '.\main\DesignUi::getCounter($toVerifyItems, 'solid').'</a>';
				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	public function products(\structure\Structure $eStructure, \Collection $cProduct, \Collection $cCategory, array $products, \Search $search, int $nProductToCheck, array $itemData): string {

		if($itemData['nToCheck'] === 0 and $nProductToCheck === 0) {
			return '<div class="util-empty">'.s("Tous vos produits ont un numéro de compte associé !").'</div>';
		}

		$h = $this->getCategories($eStructure, $cCategory, $products, $itemData['nToCheck'], $search);

		$tab = \session\SessionLib::get('preAccountingProductTab');

		if($tab === 'items') {

			$h .= '<div class="stick-md util-overflow-md">'.$this->items($eStructure, $itemData['cItem'], GET('productTab')).'</div>';

		} else {

			$form = new \util\FormUi();

			$url = LIME_REQUEST;
			$url = \util\HttpUi::removeArgument($url, 'profile');
			$url = \util\HttpUi::removeArgument($url, 'name');
			$url = \util\HttpUi::removeArgument($url, 'plant');

			$h .= '<div class="mb-2">';
				$h .= $form->openUrl($url, ['id' => 'preaccounting-payment-product', 'method' => 'get']);
					$h .= '<div class="preaccounting-products-search">';

						foreach([
							['preaccounting-products-profile', s("Type"), $form->select('profile', \product\ProductUi::p('profile')->values, $search->get('profile'), ['id' => 'preaccounting-products-profile', 'placeholder' => s("Type")])],
							['preaccounting-products-name', s("Nom du produit"), $form->text('name', $search->get('name'), ['id' => 'preaccounting-products-name', 'placeholder' => s("Nom du produit")])],
							['preaccounting-products-plant', s("Espèce"), $form->text('plant', $search->get('plant'), ['id' => 'preaccounting-products-plant', 'placeholder' => s("Espèce")])],
						] as [$id, $label, $field]) {
							// Au bureau, le champ se nomme par son texte de substitution, que le CSS ne sait pas sortir du champ
							$h .= '<label for="'.$id.'" class="form-control-label hide-md-up">'.$label.'</label>'.$field;
						}

						$h .= $form->submit(s("Chercher"), ['class' => 'btn btn-primary preaccounting-products-submit']);

						if($search->notEmpty(['from', 'to'])) {
							$h .= '<a '.attr('href', $url).' class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('x-lg').'</a>';
						}

					$h .= '</div>';
				$h .= $form->close();
			$h .= '</div>';

			if($cProduct->empty()) {
				if($search->get('profile') or $search->get('name') or $search->get('plant')) {
					$h .= '<div class="util-empty">'.s("Il n'y a pas de produit sans numéro de compte à afficher avec vos critères de recherche.").'</div>';
				} else {
					$h .= '<div class="util-empty">'.s("Il n'y a plus de produit sans numéro de compte à afficher.").'</div>';
				}
				return $h;
			}

			$h .= '<div class="stick-md">';
			$h .= '<table class="util-table-stack util-table-stack-bands util-list-cards" style="--util-table-stack-lead: 4rem" data-batch="#batch-accounting-product">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="text-center">';
							$h .= '<input type="checkbox" class="batch-all batch-all-group" batch-type="product" onclick="Preaccounting.toggleGroupSelection(this)"/>';
						$h .= '</th>';
						$h .= '<th></th>';
						$h .= '<th>'.s("Nom").'</th>';
						$h .= '<th class="text-center">'.s("Numéro de compte").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody '.\main\DesignUi::getListPress().'>';

					foreach($cProduct as $eProduct) {

						$h .= '<tr class="util-table-stack-lead">';
							$h .= '<td class="td-checkbox">';
								$h .= '<label>';
									$h .= '<input type="checkbox" name="batch[]" value="'.$eProduct['id'].'" batch-type="product" oninput="Preaccounting.changeSelection(this)"/>';
								$h .= '</label>';
							$h .= '</td>';

							$h .= '<td class="td-vignette util-table-stack-lead-cell">';
								$h .= new \media\ProductVignetteUi()->getCamera($eProduct, size: '4rem');
							$h .= '</td>';

							$h .= '<td class="product-item-name">';
								$h .= \product\ProductUi::getInfos($eProduct);
							$h .= '</td>';

							$h .= '<td class="text-center util-table-stack-action util-table-stack-action-text">';

								if($eProduct['privateAccountNumber']) {

									$value = new \account\AccountUi()->getTooltip($eProduct['privateAccountNumber'], $eProduct['privateAccount?']()->fetch($eStructure));

								} else {

									$value = '<span class="btn btn-outline-primary">'.s("Définir").'</span>';

								}

								if($eProduct->isManipulable()) {
									$h .= $eProduct->quick('privateAccountNumber', $value);
								}

							$h .= '</td>';
						$h .= '</tr>';
					}

				$h .= '</tbody>';

			$h .= '</table>';
			$h .= '</div>';

			$h .= $this->getBatch($eStructure, 'product');

		}

		return $h;

	}

	public function getBatch(\structure\Structure $eStructure, string $type, \cash\Register $eRegister = new \cash\Register(), ?string $from = NULL): string {

		$url = match($type) {
			'product' => '/product/product:updateAccountNumber?structure='.$eStructure['id'],
			'item' => '/selling/item:updateAccountNumber?structure='.$eStructure['id'],
			'line' => \structure\StructureUi::urlConnected('/invoicing/line:updateAccountNumber', $eStructure),
			'cash-item' => self::getCashAccountUrl($eStructure, $eRegister, $from),
		};
		$title = match($type) {
			'product' => s("Pour les produits sélectionnés"),
			'item' => s("Pour les articles sélectionnés"),
			'line' => s("Pour les articles sélectionnés"),
			'cash-item' => s("Pour les articles sélectionnés"),
		};

		$menu = '';

		if($type === 'product') {
			// Au téléphone, la carte cache les cases et la tête du tableau : la case de tête passe dans la barre
			$menu .= '<label class="batch-item hide-md-up">'; // au bureau, la tête du tableau porte la sienne
				$menu .= new \util\FormUi()->inputCheckbox(NULL, '1', ['class' => 'batch-all', 'batch-type' => 'product', 'oninput' => 'CheckboxField.all(document.qs(\'[data-batch="#batch-accounting-product"]\'), this.checked, \'[name="batch[]"]\'); Preaccounting.changeSelection(this)']);
				$menu .= '<span>'.s("Tout sélectionner").'</span>';
			$menu .= '</label>';
		}

		$menu .= '<a data-ajax-submit="'.$url.'" data-ajax-method="get" class="batch-item">'.\Asset::icon('journal-text').'<span>'.s("Numéro de compte").'</span></a>';

		return \util\BatchUi::group('batch-accounting-'.$type, $menu, title: $title);

	}

	/**
	 * Le bouton vers la page des rapprochements, au-dessus des opérations bancaires, des ventes et des
	 * justificatifs, qui comptent chacun ce qui les concerne (`$target`). Rien quand il n'y a rien à
	 * rapprocher (PU-6) : l'absence de bouton le dit déjà. La page s'ouvre depuis l'écran `$origin`
	 * (`ReconciliateUi::url()`), sur l'onglet de ce que le bouton compte : celui de la banque compte toutes
	 * les opérations, ventes et justificatifs, les autres tombent sur l'onglet de leur origine.
	 */
	public static function getLinkToReconciliate(\structure\Structure $eStructure, int $nSuggestion, string $btn, string $origin, bool $short = FALSE, string $target = 'payment'): string {

		if($nSuggestion === 0) {
			return '';
		}

		$label = match($target) {
			'payment' => p("{value} paiement à rapprocher", "{value} paiements à rapprocher", $nSuggestion),
			'proof' => p("{value} justificatif à rapprocher", "{value} justificatifs à rapprocher", $nSuggestion),
		};

		$h = '<a class="btn '.$btn.'" href="'.ReconciliateUi::url($origin, eStructure: $eStructure, source: ($origin === 'bank') ? 'all' : NULL).'">';
			$h .= \Asset::icon('fire').' ';
			if($short) {
				$h .= '<span class="hide-md-up">';
					$h .= $nSuggestion;
				$h .= '</span>';
				$h .= '<span class="hide-sm-down">';
					$h .= $label;
				$h .= '</span>';
			} else {
				$h .= $label;
			}
		$h .= '</a>';

		return $h;
	}

	public function getTimeline(array $months, \financialYear\FinancialYear $eFinancialYear, \Search $search, string $tab, string $url): string {

		$h = '<div class="util-card preaccounting-timeline">';

			$h .= '<div class="preaccounting-timeline-header">';

				if($eFinancialYear->notEmpty()) {

					$h .= '<h4>'.($eFinancialYear->isCashReceipts() ? s("Année {value}", $eFinancialYear->getLabel()) : s("Exercice {value}", $eFinancialYear->getLabel())).'</h4>';

				} else {

					$year = (int)mb_substr(first($months)['date'], 0, 4);

					$h .= '<div class="preaccounting-timeline-year">';
						$h .= '<a href="'.$url.'&tab='.encode($tab).'&from='.($year - 1).'-01-01&to='.($year - 1).'-12-31" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('chevron-left').'</a>';
						$h .= '<h4>'.s("Année {value}", $year).'</h4>';
						if($year < \Clock::year()) {
							$h .= '<a href="'.$url.'&tab='.encode($tab).'&from='.($year + 1).'-01-01&to='.($year + 1).'-12-31" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('chevron-right').'</a>';
						}
					$h .= '</div>';

				}

				$isWholePeriod = ($search->get('from') === first($months)['from'] and $search->get('to') === last($months)['to']);

				if($isWholePeriod === FALSE) {
					$h .= '<a href="'.$url.'&tab='.encode($tab).'&from='.first($months)['from'].'&to='.last($months)['to'].'" class="btn btn-sm btn-outline-primary">'.($eFinancialYear->notEmpty() ? s("Tout l'exercice") : s("Toute l'année")).'</a>';
				}

			$h .= '</div>';

			$h .= '<div class="util-overflow-xs">';
				$h .= '<div class="util-timeline">';

					foreach($months as $month) {

						$name = mb_ucfirst(\util\DateUi::getMonthName((int)mb_substr($month['date'], 5, 2), type: 'short'));

						$classes = ['util-timeline-month'];

						if($search->get('from') === $month['from'] and $search->get('to') === $month['to']) {
							$classes[] = 'util-timeline-selected';
						}

						$classes[] = $this->getTimelineState($month['state']);

						$content = '<small>'.$name.'</small>';
						$content .= '<b>'.match($month['state']) {
							ResumeLib::MONTH_TODO => $month['todo'],
							ResumeLib::MONTH_DONE => \Asset::icon('check-lg'),
							ResumeLib::MONTH_NONE => '–',
						}.'</b>';

						if($month['state'] === ResumeLib::MONTH_NONE) {
							$h .= '<span class="'.implode(' ', $classes).'">'.$content.'</span>';
						} else {
							$h .= '<a href="'.$url.'&tab='.encode($tab).'&from='.$month['from'].'&to='.$month['to'].'" class="'.implode(' ', $classes).'">'.$content.'</a>';
						}

					}

				$h .= '</div>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui reste à contrôler est une anomalie à corriger, pas une tâche : la couleur d'alerte.
	 */
	private function getTimelineState(string $state): string {

		return match($state) {
			ResumeLib::MONTH_TODO => 'preaccounting-import-timeline-pending',
			ResumeLib::MONTH_DONE => 'util-timeline-done',
			ResumeLib::MONTH_NONE => 'util-timeline-none',
		};

	}

	public function export(\structure\Structure $eStructure, array $operations, int $nSale, int $nInvoice, int $nCash, \Collection $cInvoice, \Collection $cWallet, \Collection $cCashExcluded, \Collection $cPaymentExcluded, \Search $search): string {

		$h = $this->getSearchFec($eStructure, $search);

		$h .= $this->getExcluded($eStructure, $cCashExcluded, $cPaymentExcluded);

		if(count($operations) > 0) {

			// Attention, le calcul est credit - debit car on va compter les contreparties pour les avoir toutes (et non pas la banque ni la caisse).
			$filteredOperations = array_filter(
				$operations,
				fn($operation) => $operation[\preaccounting\FecLib::EXTRA_FEC_COLUMN_IS_SUMMED] === 1
			);

			$totalDebit = array_sum(array_column($filteredOperations, \preaccounting\FecLib::FEC_COLUMN_DEBIT));
			$totalCredit = array_sum(array_column($filteredOperations, \preaccounting\FecLib::FEC_COLUMN_CREDIT));

			$h .= '<ul class="util-summarize util-summarize-overflow">';

				$h .= '<li>';
					$h .= '<div>';
						$h .= '<h5>'.p("Écriture", "Écritures", count($operations)).'</h5>';
						$h .= '<div>'.count($operations).'</div>';
					$h .= '</div>';
				$h .= '</li>';

				$h .= '<li>';
					$h .= '<div>';
						$h .= '<h5>';

							$h .= match($search->get('filter')) {
								NULL => s("Ventes et factures"),
								'hasInvoice' => p("Facture", "Factures", $nInvoice),
								'noInvoice' => p("Vente", "Ventes", $nSale),
								default => p("Opération de caisse", "Opérations de caisse", $nCash)
							};

						$h .= '</h5>';
							$h .= '<div>';

							$salesAndInvoicesOperations = array_filter(
								$operations,
								fn($operation) => in_array($operation[\preaccounting\FecLib::EXTRA_FEC_COLUMN_ORIGIN], ['invoice', 'invoicing', 'sale'])
							);

							$nSalesAndInvoices = count(array_unique(array_column($salesAndInvoicesOperations, \preaccounting\FecLib::FEC_COLUMN_DOCUMENT)));

							$h .= match($search->get('filter')) {
								NULL => $nSalesAndInvoices + $nCash,
								'hasInvoice' => $nSalesAndInvoices,
								'noInvoice' => $nSalesAndInvoices,
								default => $nCash,
							};

						$h .= '</div>';
					$h .= '</div>';
				$h .= '</li>';

				$h .= '<li>';
					$h .= '<div>';
						$h .= '<h5>'.s("Montant").'</h5>';
						$h .= '<div>'.\util\TextUi::money(round($totalCredit - $totalDebit, 2)).'</div>';
					$h .= '</div>';
				$h .= '</li>';

			$h .= '</ul>';

			parse_str(mb_substr(LIME_REQUEST_ARGS, 1), $args);
			$url = \structure\StructureUi::urlConnected('/preaccounting/:fec').'&'.http_build_query($args);

			$h .= '<div class="mt-2 mb-2 text-center">';
				$h .= '<a class="dropdown-toggle btn btn-lg btn-secondary" data-dropdown="bottom-down" >'.\Asset::icon('download').' '.s("Télécharger le fichier {fec}", ['fec' => '<span class="badge badge-primary">FEC</span>']).'</a>';
				$h .= '<div class="dropdown-list">';
					$h .= '<a href="'.$url.'&format=csv" class="dropdown-item" data-ajax-download data-waiter>';
						$h .= s("Au format CSV");
					$h .= '</a>';
					$h .= '<a href="'.$url.'&format=txt" class="dropdown-item" data-ajax-download data-waiter>';
						$h .= s("Au format TXT");
					$h .= '</a>';
				$h .= '</div>';
			$h .= '</div>';

			$h .= '<div class="util-overflow">';
				$h .= $this->list($eStructure, $operations, $cInvoice, $cWallet);
			$h .= '</div>';

		} else {

			if($search->empty(['id'])) {

				$h .= \main\DesignUi::getCallout('info', s("Il n'y a aucune donnée comptable à afficher."));

			} else {

				$h .= '<div class="util-empty">';
					$h .= s("Aucune vente ne correspond à vos critères de recherche.");
				$h .= '</div>';

			}

		}

		return $h;
	}

	/**
	 * Les lignes de caisse et les règlements de ventes que le fichier laisse de côté (`FecLib::generateAll()`), chacun
	 * avec la raison et le lien de l'onglet d'import, qui mènent là où il se corrige.
	 */
	public function getExcluded(\structure\Structure $eStructure, \Collection $cCash, \Collection $cPayment): string {

		if($cCash->empty() and $cPayment->empty()) {
			return '';
		}

		$content = '';

		if($cCash->notEmpty()) {

			$content .= '<p>'.p(
				"<b>Une opération de caisse</b> ne figure pas dans le fichier.",
				"<b>{value} opérations de caisse</b> ne figurent pas dans le fichier.",
				$cCash->count()
			).'</p>';

			// La dernière liste de l'encart en touche le bas
			$content .= '<ul'.($cPayment->empty() ? ' class="mb-0"' : '').'>';

				foreach($cCash as $eCash) {

					$content .= '<li>';
						$content .= s("{operation} du {date}, {amount}", [
							'operation' => encode(\cash\CashUi::getName($eCash)),
							'date' => \util\DateUi::numeric($eCash['date']),
							'amount' => \util\TextUi::money($eCash['amountIncludingVat']),
						]);
						$content .= '<div class="util-annotation">'.new SaleUi()->getIgnoredReasonText($eCash['ignoredReason'], $eCash, $eStructure).'</div>';
					$content .= '</li>';

				}

			$content .= '</ul>';

		}

		if($cPayment->notEmpty()) {

			// Chaque règlement dit sa cause sous lui : autoconsommation sans contrepartie, ou vente à 0 €
			$content .= '<p>'.p(
				"<b>Un règlement de vente</b> ne figure pas dans le fichier.",
				"<b>{value} règlements de ventes</b> ne figurent pas dans le fichier.",
				$cPayment->count()
			).'</p>';

			$content .= '<ul class="mb-0">';

				foreach($cPayment as $ePayment) {

					$content .= '<li>';
						$content .= s("Règlement de {amount} reçu le {date} pour la <link>vente n°{document}</link>", [
							'amount' => \util\TextUi::money($ePayment['amountIncludingVat']),
							'date' => \util\DateUi::numeric($ePayment['paidAt'] ?? $ePayment['sale']['deliveredAt']),
							'document' => encode($ePayment['sale']['document']),
							'link' => '<a href="'.\selling\SaleUi::url($ePayment['sale']).'">',
						]);
						$content .= '<div class="util-annotation">'.new SaleUi()->getIgnoredReasonText($ePayment['ignoredReason'], $ePayment, $eStructure).'</div>';
					$content .= '</li>';

				}

			$content .= '</ul>';

		}

		return \main\DesignUi::getCallout('warning', $content);

	}

	public function toDate(string $fecDate): string {

		if(mb_strlen($fecDate) !== 8) {
			throw new \Exception("Unknown date format.");
		}

		return mb_substr($fecDate, 0, 4).'-'.mb_substr($fecDate, 4, 2).'-'.mb_substr($fecDate, 6, 2);
	}

	public function list(\structure\Structure $eStructure, array $operations, \Collection $cInvoice, \Collection $cWallet): string {

		$nOperations = count($operations);
		if($nOperations > 100) {
			$operations = array_slice($operations, 0, 100);
		}

		$h = '<table class="tr-hover tr-even">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th rowspan="2">'.s("Date").'</th>';
					$h .= '<th colspan="2" class="text-center">'.s("Journal").'</th>';
					$h .= '<th colspan="2" class="text-center">'.s("Compte").'</th>';
					$h .= '<th colspan="2" class="text-center">'.s("Pièce justificative").'</th>';
					$h .= '<th rowspan="2" class="text-end">'.s("Débit").'</th>';
					$h .= '<th rowspan="2" class="text-end">'.s("Crédit").'</th>';
					$h .= '<th colspan="2" class="text-center">'.s("Paiement").'</th>';
				$h .= '</tr>';
				$h .= '<tr>';
					$h .= '<th>'.s("Code").'</th>';
					$h .= '<th>'.s("Libellé").'</th>';
					$h .= '<th class="text-center">'.s("Numéro").'</th>';
					$h .= '<th>'.s("Libellé").'</th>';
					$h .= '<th>'.s("Référence").'</th>';
					$h .= '<th class="text-center">'.s("Date").'</th>';
					$h .= '<th class="text-center">'.s("Date").'</th>';
					$h .= '<th>'.s("Moyen").'</th>';
				$h .= '</tr>';

			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($operations as $operation) {

					if($operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'wallet') {

						$eWallet = $cWallet->find(fn($e) => $e['id'] === (int)$operation[FecLib::FEC_COLUMN_DOCUMENT], limit: 1, default: new \payment\Wallet());

					} else {

						$eWallet = new \payment\Wallet();

					}

					$h .= '<tr>';
						$h .= '<td>';
						if($operation[FecLib::FEC_COLUMN_DATE]) {
							$h .= \util\DateUi::numeric($this->toDate($operation[FecLib::FEC_COLUMN_DATE]));
						}
						$h .= '</td>';
						$h .= '<td>'.encode($operation[FecLib::FEC_COLUMN_JOURNAL_CODE]).'</td>';
						$h .= '<td>'.encode($operation[FecLib::FEC_COLUMN_JOURNAL_TEXT]).'</td>';
						$h .= '<td class="text-center t-highlight">';
							if($operation[FecLib::FEC_COLUMN_ACCOUNT_LABEL] === '') {
								$h .= new SaleUi()->emptyData();
							} else {
								$h .= '<span class="badge badge-reference">'.encode($operation[FecLib::FEC_COLUMN_ACCOUNT_LABEL]).'</span>';
							}
						$h .= '</td>';
						$h .= '<td class="t-highlight">'.encode($operation[FecLib::FEC_COLUMN_ACCOUNT_DESCRIPTION]).'</td>';
						$h .= '<td>';
							if($operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'invoice' and $cInvoice->offsetExists($operation[FecLib::FEC_COLUMN_DOCUMENT])) {

								$document = $operation[FecLib::FEC_COLUMN_DOCUMENT];
								$url = \structure\StructureUi::urlSellingInvoices($eStructure).'?name='.urlencode($document);

							} else if($operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'sale') {

								$url = \structure\StructureUi::urlSellingSalesAll($eStructure).'?document='.$operation[FecLib::FEC_COLUMN_DOCUMENT];
								$document = s("Vente n°{value}", $operation[FecLib::FEC_COLUMN_DOCUMENT]);

							} else if($operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'register') {

								$url = '';
								$document = $operation[FecLib::FEC_COLUMN_DESCRIPTION];

							} else if($operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'wallet' and $eWallet->notEmpty()) {

								$url = \selling\CustomerUi::url($eWallet['customer']);
								$document = $operation[FecLib::FEC_COLUMN_DESCRIPTION];

							} else {

								$url = NULL;
								$document = $operation[FecLib::FEC_COLUMN_DOCUMENT];

							}

							if($url) {

								$h .= '<a class="btn btn-outline-primary btn-xs" href="'.$url.'">';
									$h .= encode($document);
								$h .= '</a>';

							} else {

								$h .= encode($document);

							}
						$h .= '</td>';
						$h .= '<td class="text-center">';
						if($operation[FecLib::FEC_COLUMN_DOCUMENT_DATE]) {
							$h .= \util\DateUi::numeric($this->toDate($operation[FecLib::FEC_COLUMN_DOCUMENT_DATE]));
						}
						$h .= '</td>';

						$h .= '<td class="t-highlight text-end">';
						if($operation[FecLib::FEC_COLUMN_DEBIT]) {
							$h .= \util\TextUi::money($operation[FecLib::FEC_COLUMN_DEBIT]);
						}
						$h .= '</td>';
						$h .= '<td class="t-highlight text-end">';
						if($operation[FecLib::FEC_COLUMN_CREDIT]) {
							$h .= \util\TextUi::money($operation[FecLib::FEC_COLUMN_CREDIT]);
						}
						$h .= '</td>';
						$h .= '<td class="text-center">';
						if($operation[FecLib::FEC_COLUMN_PAYMENT_DATE]) {
							$h .= \util\DateUi::numeric($this->toDate(($operation[FecLib::FEC_COLUMN_PAYMENT_DATE])));
						}
						$h .= '</td>';
						$h .= '<td>'.encode($operation[FecLib::FEC_COLUMN_PAYMENT_METHOD]).'</td>';
					$h .= '</tr>';
				}
			$h .= '</tbody>';

		$h .= '</table>';

		if($nOperations > 100) {
			$content = s("Seules les 100 premières écritures sont affichées.");
			$content .= '<br/>'.s("Vous pouvez télécharger le fichier {fec} pour consulter l'intégralité des données.", ['fec' => '<span class="badge badge-primary">FEC</span>']);

			$h .= \main\DesignUi::getCallout('info', $content);
		}

		return $h;

	}
}
?>
