<?php
namespace taxReturn;

/**
 * Les contrôles en tête de la liasse (R115), selon la planche de l'incrément 5 validée le 27/09/2026
 * (point 1, direction B) :
 * - un `util-deck` par niveau, les bloquants d'abord, rien du tout sans contrôle (scène c0), puis les
 *   cases à renseigner dans un troisième, sous leur seul libellé (recette du 27/09/2026) ;
 * - une ligne entière par contrôle, qui mène à sa case : la phrase, puis le feuillet et la case en petit,
 *   le montant à droite, jamais dans la phrase ;
 * - aucun geste de correction : on corrige l'écriture, la saisie ou la fiche (R19).
 *
 * Le conteneur reste en place sans contrôle, pour que l'enregistrement d'une case puisse le remplir.
 */
class ControlUi {

	/**
	 * Les phrases des contrôles se composent dans des méthodes que le PDF et le panneau de dépôt appellent aussi : le droit
	 * de la page y descend par l'objet, que seul get() pose pour l'écran de la liasse, et getGesture() le lit.
	 */
	protected bool $isWritable = TRUE;

	public function __construct() {
		\Asset::js('taxReturn', 'control.js');
	}

	public function get(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $controls, bool $isToFillOpen, array $descriptions, bool $isWritable): string {

		$this->isWritable = $isWritable;

		// Le bloc reste dans la page même vide : chaque saisie le remplace par son id
		$h = '<div id="tax-return-controls"'.(($controls !== []) ? ' class="mb-2"' : '').'>';

			$blocking = array_values(array_filter($controls, fn($control) => $control['level'] === ControlLib::BLOCKING));
			$alerts = array_values(array_filter($controls, fn($control) => ($control['level'] === ControlLib::ALERT and $control['code'] !== 'toFill')));
			$toFill = array_values(array_filter($controls, fn($control) => $control['code'] === 'toFill'));

			if($blocking !== []) {
				$h .= $this->getDeck(
					$eStructure, $eFinancialYear, $blocking, $descriptions, $isWritable,
					'<span class="color-danger">'.\Asset::icon('x-octagon').'</span> '.p("{value} contrôle bloque le dépôt", "{value} contrôles bloquent le dépôt", count($blocking))
				);
			}

			if($alerts !== []) {
				$h .= $this->getDeck(
					$eStructure, $eFinancialYear, $alerts, $descriptions, $isWritable,
					'<span class="color-warning">'.\Asset::icon('exclamation-triangle').'</span> '.p("{value} alerte à lire avant le dépôt", "{value} alertes à lire avant le dépôt", count($alerts))
				);
			}

			// Les cases à renseigner, souvent nombreuses, se replient au-delà d'un seuil (ControlLib::isToFillOpen())
			if($toFill !== []) {
				$h .= $this->getDeck(
					$eStructure, $eFinancialYear, $toFill, $descriptions, $isWritable,
					'<span class="color-todo">'.\Asset::icon('exclamation-circle').'</span> '.p("{value} case à renseigner", "{value} cases à renseigner", count($toFill)),
					isFoldable: TRUE,
					isOpen: $isToFillOpen
				);
			}

		$h .= '</div>';

		return $h;

	}

	protected function getDeck(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $controls, array $descriptions, bool $isWritable, string $title, bool $isFoldable = FALSE, bool $isOpen = TRUE): string {

		$h = '<div class="util-deck'.($isOpen ? ' util-deck-open' : '').' mb-1"'.($isFoldable ? ' onrender="TaxReturnControl.restore(this)"' : '').'>';

			$h .= \main\DesignUi::getDeckHeadVisual('', $title, toggle: $isFoldable ? attr('onclick', 'TaxReturnControl.toggle(this)') : NULL);

			$h .= '<div class="util-deck-fold">';
				foreach($controls as $control) {
					$h .= $this->getRow($eStructure, $eFinancialYear, $control, $descriptions, $isWritable);
				}
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	protected function getRow(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $control, array $descriptions, bool $isWritable): string {

		$h = '<a '.$this->getTarget($eStructure, $eFinancialYear, $control, $isWritable).' class="util-deck-row">';
			$h .= '<div class="util-deck-row-name">';
				$h .= $this->getText($control, $descriptions);
				$h .= '<p class="font-sm color-muted">'.$this->getWhere($control).'</p>';
			$h .= '</div>';
			if($control['amount'] !== NULL) {
				$h .= '<span class="text-end">'.\util\TextUi::money($control['amount'], precision: 0).'</span>';
			}
			$h .= '<span class="util-deck-arrow">'.\Asset::icon('chevron-right').'</span>';
		$h .= '</a>';

		return $h;

	}

	/**
	 * La dernière page du PDF (R129) : les contrôles restants dans une table, bloquants d'abord, ou rien s'il
	 * n'en reste aucun. Ni lien ni repli sur papier : le lieu de chaque contrôle s'écrit dans sa colonne.
	 * Pour une liasse déposée, ce sont les contrôles de sa photo : les alertes y ont été confirmées au dépôt,
	 * et aucun bloquant n'a pu passer (R118).
	 */
	public function getPdf(array $controls, array $descriptions, bool $isDeposited): string {

		if($controls === []) {
			return '';
		}

		$groups = [
			[
				array_values(array_filter($controls, fn($control) => $control['level'] === ControlLib::BLOCKING)),
				fn(int $count) => p("{value} contrôle bloque le dépôt", "{value} contrôles bloquent le dépôt", $count),
			],
			[
				array_values(array_filter($controls, fn($control) => ($control['level'] === ControlLib::ALERT and $control['code'] !== 'toFill'))),
				fn(int $count) => $isDeposited ?
					p("{value} alerte confirmée au dépôt", "{value} alertes confirmées au dépôt", $count) :
					p("{value} alerte à lire avant le dépôt", "{value} alertes à lire avant le dépôt", $count),
			],
			[
				array_values(array_filter($controls, fn($control) => $control['code'] === 'toFill')),
				fn(int $count) => $isDeposited ?
					p("{value} case laissée à renseigner au dépôt", "{value} cases laissées à renseigner au dépôt", $count) :
					p("{value} case à renseigner", "{value} cases à renseigner", $count),
			],
		];

		$h = '<table class="pdf-table-bordered tax-return-pdf-table">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Contrôle").'</th>';
					$h .= '<th>'.s("Feuillet et case").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($groups as [$controlsGroup, $title]) {

					if($controlsGroup === []) {
						continue;
					}

					$h .= '<tr class="pdf-tr-title"><td colspan="3">'.$title(count($controlsGroup)).'</td></tr>';

					foreach($controlsGroup as $control) {
						$h .= '<tr>';
							$h .= '<td>'.$this->getText($control, $descriptions).'</td>';
							$h .= '<td>'.$this->getWhere($control).'</td>';
							$h .= '<td class="text-end">'.($control['amount'] === NULL ? '' : \util\TextUi::money($control['amount'], precision: 0)).'</td>';
						$h .= '</tr>';
					}

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/**
	 * Les contrôles tels que les rappelle le panneau de dépôt (R116, R118) : une phrase par contrôle et le
	 * lieu qui mène à la case. Les cases à renseigner n'y passent pas : leur carte les compte dans son titre,
	 * et leur liste reste dans la page.
	 */
	public function getSummary(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $controls, array $descriptions): string {

		$h = '<ul>';

			foreach($controls as $control) {
				$h .= '<li>'.$this->getText($control, $descriptions).' <a '.$this->getTarget($eStructure, $eFinancialYear, $control, TRUE).'>'.$this->getWhere($control).'</a></li>';
			}

		$h .= '</ul>';

		return $h;

	}

	/**
	 * Où mène une ligne : la fiche de l'associé quand on peut la corriger, le registre pour un écart qui
	 * vient de lui, et sinon l'onglet du feuillet puis sa case (TaxReturnControl.go()).
	 */
	protected function getTarget(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $control, bool $isWritable): string {

		if(
			in_array($control['code'], ['associate', 'associateSiren', 'associateSirenMissing', 'associateBornAbroad'], TRUE) and
			$isWritable
		) {
			return 'href="'.AssociateUi::urlUpdate($eStructure, $eFinancialYear, $control['associate']).'"';
		}

		if($control['code'] === 'register') {
			return 'href="'.\structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure).'/immobilisations?tab='.$control['gap']['tab'].'"';
		}

		$go = 'data-url="'.TaxReturnUi::url($eStructure, $eFinancialYear).'" onclick="TaxReturnControl.go(this, event)"';

		// Les comptes non classés sont sous les feuillets, hors de tout onglet
		if(
			in_array($control['code'], ['unclassified', 'bondPremium', 'corporateTax'], TRUE) or
			($control['code'] === 'balance' and $control['case'] === NULL)
		) {
			return 'href="#tax-return-unclassified" '.$go;
		}

		[$tab, $anchor] = $this->getAnchor($control);

		return 'href="'.$anchor.'" data-tab="'.$tab.'" '.$go;

	}

	/**
	 * L'onglet et l'ancre d'un contrôle : la case quand elle a la sienne, et sinon son cadre.
	 */
	protected function getAnchor(array $control): array {

		$case = $control['case'];

		return match($control['code']) {
			'associate', 'associateSiren', 'associateSirenMissing', 'associateBornAbroad', 'sharesProfitShare', 'sharesCapitalShare', 'sharesGaec', 'sharesYoungFarmerExcess' => ['t', '#tax-return-associates'],
			'sharesResult', 'sharesCompensation', 'sharesCorporateTax' => ['t', '#tax-return-shares'],
			'unpriced', 'undated', 'disposals', 'disposalNature', 'disposalDeferred', 'disposalStartReal', 'disposalIndemnityDeposited', 'titleProvisions' => ['c', '#tax-return-disposals'],
			'dotations' => ['c', '#tax-return-fixed-assets-total'],
			'priceIncrease', 'cows', 'cowsReduction', 'cowsCeiling', 'cowsUnchecked', 'cowsClosed', 'cowsDeduction', 'excess' => ['d', '#tax-return-provisions'],
			'generalExpenses', 'travelExpenses' => ['t', '#tax-return-general-expenses'],
			default => $this->getCaseAnchor($case, $control['key']),
		};

	}

	protected function getCaseAnchor(string $case, ?string $key): array {

		if($case === ResultLib::PROVISIONS) {
			return ['d', '#tax-return-provisions'];
		}

		if(array_key_exists($case, ShareLib::CODES)) {
			return ['t', '#tax-return-shares'];
		}

		if(array_key_exists($case, DeclarationLib::CASES)) {
			return [
				in_array($case, DeclarationUi::TER, TRUE) ? 't' : 'p',
				'#tax-return-case-'.DeclarationUi::getBodyCode($case)
			];
		}

		if(array_key_exists($case, ResultLib::CASES)) {
			return ['b', '#tax-return-case-'.$case];
		}

		// Une case d'amortissement est la seconde colonne de la ligne de sa case brute, qui porte seule l'ancre
		$gross = array_search($case, Form2139_2026Lib::DEPRECIATIONS, TRUE);

		return [
			new TaxReturnUi()->getSheet($case) === '2139-A' ? 'a' : 'b',
			'#tax-return-case-'.(($gross === FALSE) ? $case : $gross)
		];

	}

	/**
	 * Le feuillet et la case, ou le cadre, sous la phrase (R115).
	 */
	protected function getWhere(array $control): string {

		$case = $control['case'];

		return match($control['code']) {
			'result' => s("2139-B, case FS"),
			'associate', 'associateSiren', 'associateSirenMissing', 'associateBornAbroad' => s("2139-Ter, fiche de l'associé"),
			'siret' => s("2139, cadre A"),
			'unpriced', 'undated', 'disposals', 'disposalNature', 'disposalDeferred', 'disposalStartReal', 'disposalIndemnityDeposited', 'titleProvisions' => s("2139-Bis, cadre E"),
			'dotations' => s("2139-Bis, cadre D"),
			'balance' => ($case === NULL) ? s("Comptes non classés") : s("2139-A, total de l'actif et case CP"),
			'balanceRounding' => s("2139-A, total de l'actif et case CP"),
			'cashAccounting', 'cashAccountingUnclosed' => s("2139-A, cases BC et CK"),
			'unclassified', 'bondPremium', 'corporateTax' => s("Comptes non classés"),
			'register' => s("Registre des immobilisations"),
			'priceIncrease', 'cows', 'cowsReduction', 'cowsCeiling', 'cowsUnchecked', 'cowsClosed', 'cowsDeduction' => s("2139-E, provisions réglementées"),
			'excess' => s("2139-E, amortissements dérogatoires"),
			'declarationTotals', 'dep', 'depCeiling', 'depUnchecked', 'youngFarmer', 'youngFarmerAncillary' => s("2139, cadre B"),
			'generalExpenses', 'travelExpenses' => s("2139-Ter, cadre G"),
			'sharesProfitShare', 'sharesCapitalShare', 'sharesGaec' => s("2139-Ter, fiches des associés"),
			'sharesYoungFarmerExcess' => s("2139-Ter, fiche de l'associé"),
			'sharesResult', 'sharesCompensation', 'sharesCorporateTax' => s("2139-Ter, cadre F"),
			'toFill' => in_array($case, ResultLib::SPLIT, TRUE) ?
				s("2139-B, cases HD, HE et HF") :
				$this->getCaseWhere($case, $control['key']),
			default => $this->getCaseWhere($case, $control['key']),
		};

	}

	public function getCaseWhere(string $case, ?string $key): string {

		if($case === ResultLib::PROVISIONS) {
			return s("2139-E, cadre C");
		}

		if(array_key_exists($case, ShareLib::CODES)) {
			return s("2139-Ter, cadre F");
		}

		if(array_key_exists($case, DeclarationLib::CASES)) {
			return new DeclarationUi()->getCaseWhere($case);
		}

		if(array_key_exists($case, ResultLib::CASES) or $key !== NULL) {
			return s("2139-B, case {value}", $case);
		}

		return s("{sheet}, case {case}", ['sheet' => new TaxReturnUi()->getSheet($case), 'case' => $case]);

	}

	protected function getGesture(string $text): string {
		return TaxReturnUi::getGesture($text, $this->isWritable);
	}

	/**
	 * La phrase d'un contrôle, sans son montant, qui s'affiche à droite (planche i5, point 1).
	 */
	protected function getText(array $control, array $descriptions): string {

		$gap = $control['gap'];

		return match($control['code']) {
			'result' => s("Aucun résultat n'est déclaré, ni bénéfice en FS ni déficit en FT.").$this->getGesture(s("Saisissez le bénéfice en FS ou le déficit en FT.")),
			'associate' => $this->getAssociateText($control['associate'], $gap),
			'associateSiren' => s("Le SIREN {siren} de {name} n'est pas valide, sa clé est fausse.", ['siren' => encode($gap), 'name' => encode($control['associate']['legalName'])]),
			'associateSirenMissing' => s("Le SIREN de {name} n'est pas renseigné.", ['name' => encode($control['associate']['legalName'])]),
			'associateBornAbroad' => s("Le lieu de naissance de {name} est hors de France. La 2139-Ter demande tout de même un département de naissance, et cette case n'est pas remplie.", ['name' => encode($control['associate']->getName())]).$this->getGesture(s("Demandez la valeur à votre service des impôts des entreprises avant de déposer.")),
			'openingDate' => s("La date d'ouverture déclarée, le {date}, est hors du mois d'ouverture de l'exercice, qui commence le {limit}.", $this->getPeriodArguments($gap)).$this->getGesture(s("Saisissez une date de ce mois, ou revenez au calcul.")),
			'closingDate' => s("La date de clôture déclarée, le {date}, est hors du mois de clôture de l'exercice, qui finit le {limit}.", $this->getPeriodArguments($gap)).$this->getGesture(s("Saisissez une date de ce mois, ou revenez au calcul.")),
			'periodOrder' => s("La date d'ouverture ne peut pas suivre la date de clôture."),
			'openingOperations' => s("Vous déclarez une ouverture le {date}, et la première écriture de l'exercice est datée du {operation}.", $this->getPeriodArguments($gap)).$this->getGesture(s("Vérifiez la date déclarée et celle de vos écritures.")),
			'closingOperations' => s("Vous déclarez une clôture le {date}, et une écriture de l'exercice est datée du {operation}.", $this->getPeriodArguments($gap)).$this->getGesture(s("Vérifiez la date déclarée et celle de vos écritures.")),
			'openingPeriod' => s("L'ouverture est déclarée au {date}, et « Création ou cessation en cours d'année » est à « Non ».", $this->getPeriodArguments($gap)).$this->getGesture(s("Si votre activité a commencé ce jour-là, choisissez « Oui ».")),
			'closingPeriod' => s("La clôture est déclarée au {date}, et « Création ou cessation en cours d'année » est à « Non ».", $this->getPeriodArguments($gap)).$this->getGesture(s("Si la cessation a eu lieu ce jour-là, choisissez « Oui », puis renseignez « Cessation » et « Date de la cessation ».")),
			'cessationDate' => s("La cessation est datée du {date}, hors de la période déclarée du {start} au {end}.", [
				'date' => \util\DateUi::numeric($gap['date'], \util\DateUi::DATE),
				'start' => \util\DateUi::numeric($gap['start'], \util\DateUi::DATE),
				'end' => \util\DateUi::numeric($gap['end'], \util\DateUi::DATE),
			]).$this->getGesture(s("Vérifiez la date de cessation et les dates de la période déclarée.")),
			'cessationPeriod' => $this->getCessationPeriodText($control['case'], $gap),
			'siret' => ($gap === NULL) ?
				s("Le numéro SIRET de la structure n'est pas renseigné.") :
				s("Le numéro SIRET {value} n'est pas valide.", encode($gap)),
			'uncomputed' => $this->getUncomputedText($gap),
			'unpriced' => p(
				"{value} cession du registre n'a pas de prix de cession, sa plus-value ou sa moins-value n'est donc pas classée dans le cadre E.",
				"{value} cessions du registre n'ont pas de prix de cession, leur plus-value ou leur moins-value n'est donc pas classée dans le cadre E.",
				$gap
			),
			'undated' => p(
				"{value} cession du registre n'a ni date d'acquisition ni date de mise en service. Sa durée de détention ne peut pas être calculée, et sa plus-value ou sa moins-value n'est donc pas classée dans le cadre E.",
				"{value} cessions du registre n'ont ni date d'acquisition ni date de mise en service. Leur durée de détention ne peut pas être calculée, et leur plus-value ou leur moins-value n'est donc pas classée dans le cadre E.",
				$gap
			),
			'balance' => $this->getBalanceText($gap, $descriptions),
			'balanceRounding' => s("L'actif et le passif diffèrent d'un écart d'arrondi ({assets} contre {liabilities}).", $this->getBalanceArguments($gap)),
			'cropAdvances' => s("Des variations d'avances aux cultures (comptes 3114 ou 3115) sont passées au compte 603 sur cet exercice. Sur la 2139, elles vont en production stockée, case EG, au compte 7135.").$this->getGesture(s("Extournez ces écritures, puis passez-les de nouveau au compte 7135.")),
			'sales' => s("Des ventes ou des rabais sont restés aux comptes 701 ou 709 et n'entrent dans aucune case de EA à ED. Ils sont comptés dans EP, qui est donc différent de la somme des cases affichées.").$this->getGesture(s("Ventilez-les entre 7011 et 7014.")),
			'unclassified' => (count($gap) === 1) ?
				s("Le compte {account} n'est pas soldé et n'entre dans aucune case.", ['account' => encode(trim(array_key_first($gap).' '.$descriptions[(string)array_key_first($gap)]))]) :
				s("{value} comptes ne sont pas soldés et n'entrent dans aucune case.", count($gap)),
			'bondPremium' => p("Le compte {accounts} n'est pas soldé. Les primes de remboursement des emprunts n'ont aucune case au 2139-A.", "Les comptes {accounts} ne sont pas soldés. Les primes de remboursement des emprunts n'ont aucune case au 2139-A.",
				count($gap),
				['accounts' => $this->getAccounts(array_keys($gap), $descriptions)]
			).$this->getGesture(s("Demandez à votre service des impôts des entreprises où les déclarer.")),
			'corporateTax' => p("Le compte {accounts} n'est pas soldé, alors que l'exercice est à l'impôt sur le revenu. Ce compte n'a aucune case sur la 2139, et le bilan de la liasse ne peut pas être équilibré.", "Les comptes {accounts} ne sont pas soldés, alors que l'exercice est à l'impôt sur le revenu. Ces comptes n'ont aucune case sur la 2139, et le bilan de la liasse ne peut pas être équilibré.",
				count($gap),
				['accounts' => $this->getAccounts(array_keys($gap), $descriptions)]
			).$this->getGesture(p("Soldez-le, ou vérifiez l'impôt choisi pour l'exercice.", "Soldez-les, ou vérifiez l'impôt choisi pour l'exercice.", count($gap))),
			'bare' => p("Le compte {accounts} n'est pas ventilé par nature de bien, son solde est donc compté en {case}, la case des autres immobilisations corporelles.", "Les comptes {accounts} ne sont pas ventilés par nature de bien, leur solde est donc compté en {case}, la case des autres immobilisations corporelles.",
				count($gap),
				['accounts' => $this->getList($gap), 'case' => $control['case']]
			).$this->getGesture(p("Ventilez-le pour que chaque montant aille à la case de son bien, incorporel ou corporel.", "Ventilez-les pour que chaque montant aille à la case de son bien, incorporel ou corporel.", count($gap))),
			'chargeTransfer' => p("Le solde du compte {accounts} est compté en {case}. Les transferts de charges ne figurent plus au plan comptable pour les exercices ouverts depuis le 1er janvier 2025.", "Le solde des comptes {accounts} est compté en {case}. Les transferts de charges ne figurent plus au plan comptable pour les exercices ouverts depuis le 1er janvier 2025.",
				count($gap),
				['accounts' => $this->getList($gap), 'case' => $control['case']]
			).$this->getGesture(p("Reclassez ce montant selon sa nature, le plus souvent en diminution de la charge qu'il transférait.", "Reclassez ces montants selon leur nature, le plus souvent en diminution de la charge qu'ils transféraient.", count($gap))),
			'liaison' => p("Le compte de liaison {accounts} n'est pas soldé, et son solde est compté en CS avec les emprunts et dettes assimilées.", "Les comptes de liaison {accounts} ne sont pas soldés, et leur solde est compté en CS avec les emprunts et dettes assimilées.",
				count($gap),
				['accounts' => $this->getList(array_map(strval(...), array_keys($gap)))]
			).$this->getGesture(p("Soldez ce compte avant d'établir les comptes annuels.", "Soldez ces comptes avant d'établir les comptes annuels.", count($gap))),
			'register' => $this->getRegisterText($gap),
			'grantsAccounts' => $gap['isEmpty'] ?
				s("Vous avez {value} de subventions d'équipement aux comptes 13 au {date}, mais aucune fiche de subvention au registre des immobilisations.", [
					'value' => \util\TextUi::money($gap['accounts']),
					'date' => \util\DateUi::numeric($gap['date']),
				]).$this->getGesture(s("Créez une fiche par subvention reçue, ou saisissez vous-même le montant de la ligne des subventions.")) :
				s("Vos fiches de subvention et vos comptes 13 ne donnent pas le même montant.").$this->getGesture(s("Vérifiez au registre des immobilisations qu'il y a une fiche par subvention reçue, avec son bon montant, ou corrigez vous-même le montant de la ligne des subventions.")),
			'depLeft' => s("Vous passez au micro-BA en {next}. Les sommes déduites au titre de l'épargne de précaution et pas encore utilisées sont réintégrées au résultat de {year}, la dernière année imposée au réel.", ['next' => (int)mb_substr($gap, 0, 4) + 1, 'year' => (int)mb_substr($gap, 0, 4)]).$this->getGesture(s("Reportez-les dans les réintégrations.")),
			'dotations' => s("Le total de la colonne 8 du cadre D ({column}) et les dotations aux amortissements du compte 6811 ({charge}) diffèrent.", [
					'column' => \util\TextUi::money($gap['column'], precision: 0),
					'charge' => \util\TextUi::money($gap['charge'], precision: 0),
				]).' '.($gap['isRounding'] ?
					$this->getRoundingText() :
					s("Une dotation de l'exercice est portée à un compte d'amortissement qui n'amortit aucun compte du cadre D, ou le compte 6811 porte une charge qui n'est pas une dotation aux comptes 28.")
				),
			'titleProvisions' => $this->getTitleProvisionText($control['key'], $gap),
			'disposals' => p(
				"{value} cession de l'exercice, écrite en {accounts}, n'a pas de fiche au registre des immobilisations, sa plus-value ou sa moins-value n'est donc pas classée dans le cadre E.",
				"{value} cessions de l'exercice, écrites en {accounts}, n'ont pas de fiche au registre des immobilisations, leur plus-value ou leur moins-value n'est donc pas classée dans le cadre E.",
				$gap['count'],
				['accounts' => $this->getList($gap['accounts'])]
			),
			'disposalNature' => p("{value} cession de l'exercice porte sur un bien {accounts}, dont le compte ne précise pas s'il est amortissable. Elle est classée d'après sa fiche.", "{value} cessions de l'exercice portent sur des biens {accounts}, dont le compte ne précise pas s'ils sont amortissables. Elles sont classées d'après leur fiche.",
				$gap['count'],
				['accounts' => p("du compte {list}", "des comptes {list}", count($gap['accounts']), ['list' => $this->getList($gap['accounts'])])]
			).$this->getGesture(s("Créez les prochains biens de ce type sur le compte 2121 s'ils sont amortissables, ou sur le compte 2125 s'ils ne le sont pas.")),
			'disposalDeferred' => p(
				"{value} cession de l'exercice dégage une moins-value à court terme sur un bien amortissable qui n'a jamais été amorti. Des amortissements différés la diminueraient, et vous pouvez les saisir dans le détail de la cession.",
				"{value} cessions de l'exercice dégagent une moins-value à court terme sur un bien amortissable qui n'a jamais été amorti. Des amortissements différés la diminueraient, et vous pouvez les saisir dans le détail de chaque cession.",
				$gap['count']
			),
			'disposalStartReal' => $this->getStartRealText($gap),
			'disposalIndemnityDeposited' => $this->getIndemnityDepositedText($gap),
			'priceIncrease' => p(
				"Il y a au compte {accounts} une provision pour hausse des prix, que l'article 72 C du code général des impôts interdit aux exploitants agricoles. Elle figure au 2139-E telle qu'elle est écrite.",
				"Il y a aux comptes {accounts} une provision pour hausse des prix, que l'article 72 C du code général des impôts interdit aux exploitants agricoles. Elle figure au 2139-E telle qu'elle est écrite.",
				count($gap),
				['accounts' => $this->getList($gap)]
			),
			'cows' => s("La provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes saisie au 2139-E dépasse le solde des comptes de provisions réglementées.").$this->getGesture(s("Passez cette provision en comptabilité, au compte 148.")),
			'cowsReduction' => $this->getCowsReductionText($gap),
			'cowsCeiling' => $this->getCowsCeilingText($gap),
			'cowsUnchecked' => s("La dotation de {dotation} à la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes n'est pas comparée à son plafond (article 73 A du code général des impôts). Ce plafond dépend du nombre d'associés exploitants, qui n'est pas renseigné sur l'exercice.", [
				'dotation' => \util\TextUi::money($gap['dotation'], precision: 0),
			]).$this->getGesture(s("Renseignez ce nombre en modifiant l'exercice comptable.")),
			'cowsClosed' => s("Une dotation de {dotation} à la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes est saisie pour un exercice clos en {year}. Cette provision n'est ouverte qu'aux exercices clos du 1er janvier {first} au 31 décembre {last} (article 73 A du code général des impôts).", [
				'first' => ProvisionLib::COWS_YEARS[0],
				'last' => ProvisionLib::COWS_YEARS[1],
				'year' => $gap['year'],
				'dotation' => \util\TextUi::money($gap['dotation'], precision: 0),
			]).$this->getGesture(s("Retirez cette dotation.")),
			'cowsDeduction' => s("Une dotation de {dotation} à la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes est saisie pour un exercice clos en {year}. Pour un même exercice, cette provision ne peut pas être cumulée avec la déduction de 150 € par vache de l'article 70 de la loi de finances pour 2024 (article 73 A du code général des impôts).", [
				'year' => $gap['year'],
				'dotation' => \util\TextUi::money($gap['dotation'], precision: 0),
			]).$this->getGesture(s("Retirez la dotation si vous pratiquez cette déduction, et gardez-la sinon.")),
			'excess' => $this->getExcessText($control['key'], $gap),
			'totals' => $this->getTotalsText($control['case'], $gap),
			'declarationTotals' => s("{label} est saisi manuellement à {value}, alors que le calcul donne {computed}.", [
				'label' => match($control['case']) {
					DeclarationLib::TOTAL_PROFIT => s("Le total de la colonne 1 de la page 1"),
					DeclarationLib::TOTAL_LOSS => s("Le total de la colonne 2 de la page 1"),
					DeclarationLib::PROFIT => s("Le bénéfice g de la page 1"),
					DeclarationLib::LOSS => s("Le déficit h de la page 1"),
				},
				'value' => \util\TextUi::money((int)$gap['value'], precision: 0),
				'computed' => \util\TextUi::money((int)$gap['computed'], precision: 0),
			]),
			// R109, CL-127
			'dep' => s("La déduction pour épargne de précaution ({dep}) dépasse le bénéfice avant cette déduction ({before}), alors qu'elle ne peut ni créer ni augmenter un déficit.", [
				'dep' => \util\TextUi::money($gap['dep'], precision: 0),
				'before' => \util\TextUi::money($gap['before'], precision: 0),
			]),
			'depCeiling' => $this->getDepCeilingText($gap),
			'depUnchecked' => $this->getDepUncheckedText($gap),
			'youngFarmer' => $this->getYoungFarmerText($gap),
			'generalExpenses' => $this->getGeneralExpensesText($control['case'], $gap),
			'travelExpenses' => s("Les voyages et missions des comptes 6251 et 6256 ({travels}) et les frais de réception du compte 6257 ({receptions}) dépassent ensemble le seuil de {threshold}.", [
				'travels' => \util\TextUi::money($gap['travels'], precision: 0),
				'receptions' => \util\TextUi::money($gap['receptions'], precision: 0),
				'threshold' => \util\TextUi::money($gap['threshold'], precision: 0),
			]).$this->getGesture(s("Reportez la part de ces voyages et missions qui relève de réceptions dans la case des frais de réception du cadre G.")),
			'parts' => s("{part} ({value}) dépasse {line} ({lineValue}), dont elle n'est qu'une partie.", [
				'part' => $control['case'],
				'value' => $gap['isAmount'] ? \util\TextUi::money($gap['value'], precision: 0) : \util\TextUi::number($gap['value']),
				'line' => $gap['line'],
				'lineValue' => $gap['isAmount'] ? \util\TextUi::money($gap['lineValue'], precision: 0) : \util\TextUi::number($gap['lineValue']),
			]),
			'compensationCredit' => p("Le solde du compte {accounts} est créditeur. Une réintégration ne peut pas être négative, FM est donc portée à 0.", "Le solde des comptes {accounts}, pris ensemble, est créditeur. Une réintégration ne peut pas être négative, FM est donc portée à 0.",
				count($gap['accounts']),
				['accounts' => $this->getAccounts(array_keys($gap['accounts']), $descriptions)]
			).$this->getGesture(p("Vérifiez les écritures de ce compte.", "Vérifiez les écritures de ces comptes.", count($gap['accounts']))),
			'replacementIncome' => p("{amount} de produits sont enregistrés sur le compte {accounts}. S'il s'agit d'indemnités journalières ou d'autres revenus de remplacement, ajoutez-les en HN.", "{amount} de produits sont enregistrés sur les comptes {accounts}. S'il s'agit d'indemnités journalières ou d'autres revenus de remplacement, ajoutez-les en HN.",
				count($gap['accounts']),
				['accounts' => $this->getAccounts(array_keys($gap['accounts']), $descriptions), 'amount' => \util\TextUi::money($gap['amount'], precision: 0)]
			),
			'penalties' => $this->getPenaltiesText($gap, $descriptions, 'FP'),
			'youngFarmerAncillary' => s("Des recettes accessoires de l'article 75 du CGI sont rattachées au bénéfice agricole, et un abattement en faveur des jeunes agriculteurs de {allowance} est saisi. La part du bénéfice que produisent ces recettes n'a pas droit à l'abattement.", [
				'allowance' => \util\TextUi::money($gap['allowance'], precision: 0),
			]).$this->getGesture(s("Si vous avez calculé l'abattement avec cette part, recalculez-le sans elle.")),
			'areas' => s("La superficie totale HC ({hc}) est différente de la somme de HB, HD, HE et HF ({sum}).", [
				'hc' => new ResultUi()->getValue('HC', $gap['HC']),
				'sum' => new ResultUi()->getValue('HC', $gap['sum']),
			]),
			'sharesProfitShare' => s("Le total des droits dans les bénéfices des associés est de {value} % au lieu de 100 %.", $this->getPercent($gap['sum'])),
			'sharesCapitalShare' => s("Le total des parts du capital des associés est de {value} % au lieu de 100 %.", $this->getPercent($gap['sum'])),
			'sharesResult' => $this->getSharesResultText($gap),
			'sharesCompensation' => $this->getCompensationText($gap),
			'sharesInterest' => s("Les intérêts statutaires des associés sont de {interests}, et aucune ligne libre n'est saisie en FP.", ['interests' => \util\TextUi::money($gap['interests'], precision: 0)]).$this->getGesture(s("S'ils sont passés en charge, réintégrez-les en FP sur une ligne libre.")),
			'sharesYoungFarmerExcess' => s("L'abattement en faveur des jeunes agriculteurs de {name} ({allowance}) dépasse sa part du résultat avant abattement ({before}), alors qu'il ne peut pas créer de déficit.", [
				'name' => encode($control['associate']->getName()),
				'allowance' => \util\TextUi::money($gap['allowance'], precision: 0),
				'before' => \util\TextUi::money($gap['before'], precision: 0),
			]),
			'sharesGaec' => p(
				"Le GAEC déclare {expected} associé pour l'exercice, et la liasse en compte {value}.",
				"Le GAEC déclare {expected} associés pour l'exercice, et la liasse en compte {value}.",
				$gap['expected'],
				['expected' => $gap['expected'], 'value' => $gap['count']]
			),
			'sharesCorporateTax' => s("Si l'associé {name} est soumis à l'impôt sur les sociétés, sa part est à redéterminer selon les règles de cet impôt (article 238 bis K, I du CGI).", ['name' => encode($control['associate']['legalName'])]),
			'cashAccounting' => s("Vous tenez cette comptabilité en trésorerie, et vous saisirez vos créances et vos dettes à la date de clôture. D'ici là, les cases des clients (BC), des fournisseurs (CK) et des autres créances et dettes ne sont pas justes, et vous ne pouvez pas déposer la liasse."),
			'cashAccountingUnclosed' => s("Vous tenez cette comptabilité en trésorerie et l'exercice n'est pas clos. Avant de déposer, saisissez vos créances et vos dettes à la date de clôture, sans lesquelles les cases des clients (BC), des fournisseurs (CK) et des autres créances et dettes ne sont pas justes."),
			// Le titre du deck dit déjà que la case est à renseigner
			'toFill' => in_array($control['case'], ResultLib::SPLIT, TRUE) ?
				s("Répartition de la superficie de l'exploitation") :
				$this->getCaseLabel($control['case'], $control['key']),
			'changed' => $this->getChangedText($control),
		};

	}

	protected function getAssociateText(Associate $eAssociate, array $missing): string {

		// Sans nom ni prénoms, la fiche ne dit plus de qui elle parle
		$name = array_intersect(['lastName', 'firstNames'], $missing) === ['lastName', 'firstNames'] ?
			s("cet associé") :
			encode($eAssociate->getName());

		if(count($missing) === 1) {

			return match(first($missing)) {
				'lastName' => s("Le nom de naissance de {name} n'est pas renseigné.", ['name' => $name]),
				'firstNames' => s("Les prénoms de {name} ne sont pas renseignés.", ['name' => $name]),
				'birthDate' => s("La date de naissance de {name} n'est pas renseignée.", ['name' => $name]),
				'birthCity' => s("La ville de naissance de {name} n'est pas renseignée.", ['name' => $name]),
				'birthDepartment' => s("Le département de naissance de {name} n'est pas renseigné.", ['name' => $name]),
				'birthCountry' => s("Le pays de naissance de {name} n'est pas renseigné.", ['name' => $name]),
			};

		}

		$items = array_map(fn($property) => match($property) {
			'lastName' => s("son nom de naissance"),
			'firstNames' => s("ses prénoms"),
			'birthDate' => s("sa date de naissance"),
			'birthCity' => s("sa ville de naissance"),
			'birthDepartment' => s("son département de naissance"),
			'birthCountry' => s("son pays de naissance"),
		}, $missing);

		return s("Il manque {list} sur la fiche de {name}.", ['name' => $name, 'list' => $this->getList($items)]);

	}

	/**
	 * GA restée à renseigner. Un chevauchement se nomme, la TVA n'étant pas absente mais comptée deux fois ; les
	 * autres causes se lisent dans la note de la case.
	 */
	protected function getUncomputedText(array $gap): string {

		$overlaps = array_filter($gap, fn(array $missing) => $missing['type'] === VatLib::OVERLAP);

		if($overlaps === []) {
			return s("La TVA collectée ne peut pas être calculée, car vos déclarations de TVA ne couvrent pas tout l'exercice.").$this->getGesture(s("Saisissez-la en GA."));
		}

		$texts = array_map(fn(array $missing) => new ResultUi()->getOverlap($missing), $overlaps);

		return s("La TVA collectée n'est pas calculée. {overlaps}.", ['overlaps' => implode('. ', $texts)]).$this->getGesture(s("Saisissez-la en GA."));

	}

	/**
	 * Les dates d'un écart de la période déclarée (PeriodLib::getGaps()), telles qu'elles s'affichent.
	 */
	protected function getPeriodArguments(array $gap): array {
		return array_map(fn(string $date) => \util\DateUi::numeric($date, \util\DateUi::DATE), $gap);
	}

	/**
	 * La période imposée finit le jour de la cessation (BOI-BIC-CESS-30-10 § 1). La clôture que la liasse déclare y va
	 * quand elle se corrige et que la cessation tombe dans le dernier mois de l'exercice : le contrôle vise alors sa case.
	 * Dans un mois antérieur, ou quand un exercice suit, seule la date de cessation reste à vérifier. Une société liquidée
	 * cesse à l'approbation des comptes du liquidateur, et non à l'arrêt de son activité : les trois cas le lui disent, avant
	 * le geste, dont la réponse peut en changer.
	 */
	protected function getCessationPeriodText(string $case, array $gap): string {

		$arguments = [
			'date' => \util\DateUi::numeric($gap['date'], \util\DateUi::DATE),
			'end' => \util\DateUi::numeric($gap['end'], \util\DateUi::DATE),
		];

		if($gap['isEndCopied']) {
			$text = s("La cessation est datée du {date}, mais un autre exercice suit celui-ci. La date de clôture peut être corrigée seulement sur le dernier exercice.", $arguments);
			$gesture = s("Si la date de cessation est fausse, corrigez-la.");
		} else if($case === DeclarationLib::END) {
			$text = s("La cessation est datée du {date}, mais la liasse couvre l'exercice jusqu'au {end}. La période déclarée doit prendre fin le jour de la cessation.", $arguments);
			$gesture = s("Corrigez la date de clôture, ou la date de cessation si elle est fausse.");
		} else {
			$text = s("La cessation est datée du {date}, mais la liasse couvre l'exercice jusqu'au {end}. La période déclarée doit prendre fin le jour de la cessation. Dans {siteName}, la date de clôture ne peut pas sortir du dernier mois de l'exercice.", $arguments);
			$gesture = s("Si la date de cessation est fausse, corrigez-la.");
		}

		if($gap['isCompany']) {
			$text .= ' '.s("Après une liquidation, la cessation a lieu le jour où les associés approuvent les comptes du liquidateur, et non le jour où l'activité s'arrête.");
		}

		return $text.$this->getGesture($gesture);

	}

	/**
	 * La minoration de la provision de l'article 73 A, dite dès qu'une dotation est saisie : que l'exploitant soit partie
	 * à un engagement contractuel pluriannuel de vente, et si la dotation saisie est déjà minorée, seul le déclarant le
	 * sait (ProvisionLib::getCowsGaps()). La phrase dit donc ce que la case attend, puis la dotation que donnerait une
	 * hausse de valeur saisie avant minoration, sans affirmer l'une ou l'autre lecture.
	 * Quand le nombre d'associés exploitants manque, elle ne donne aucun plafond.
	 */
	protected function getCowsReductionText(array $gap): string {

		$text = s("Sans engagement contractuel pluriannuel de vente à la clôture (articles L. 631-24 à L. 631-26 du code rural et de la pêche maritime), la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes et son plafond sont réduits de {reduction} % pour un exercice clos en {year} (article 73 A du code général des impôts).", [
			'year' => $gap['year'],
			'reduction' => $gap['reduction'],
		]).' ';

		$values = [
			'dotation' => \util\TextUi::money($gap['dotation'], precision: 0),
			'reduced' => \util\TextUi::money($gap['reduced'], precision: 0),
		];

		if($gap['reducedCeiling'] === NULL) {
			$text .= s("Si vous avez saisi {dotation} sans appliquer cette réduction, la dotation est de {reduced}, dans la limite du plafond réduit.", $values);
		} else {
			$text .= s("La dotation est alors de {reducedCeiling} au plus. Si vous avez saisi {dotation} sans appliquer cette réduction, la dotation est de {reduced}.", $values + ['reducedCeiling' => \util\TextUi::money($gap['reducedCeiling'], precision: 0)]);
		}

		return $text.$this->getGesture(s("Sans cet engagement, corrigez la dotation si elle n'a pas encore été réduite."));

	}

	/**
	 * Le plafond de l'article 73 A, que la dotation dépasse dans tous les cas, ou seulement minoré, sans engagement
	 * contractuel pluriannuel de vente (ProvisionLib::getCowsGaps()).
	 */
	protected function getCowsCeilingText(array $gap): string {

		$values = [
			'dotation' => \util\TextUi::money($gap['dotation'], precision: 0),
			'ceiling' => \util\TextUi::money($gap['ceiling'], precision: 0),
			'reducedCeiling' => \util\TextUi::money($gap['reducedCeiling'], precision: 0),
			'reduction' => $gap['reduction'],
			'base' => \util\TextUi::money(ProvisionLib::COWS_CEILING, precision: 0),
		];

		if($gap['dotation'] <= $gap['ceiling']) {
			return s("Sans engagement contractuel pluriannuel de vente à la clôture, le plafond de la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes est réduit de {reduction} % pour un exercice clos en {year}, à {reducedCeiling} (article 73 A du code général des impôts). La dotation de {dotation} le dépasse. Avec un tel engagement, le plafond est de {ceiling}.", $values + ['year' => $gap['year']]).$this->getGesture(s("Sans cet engagement, ramenez la dotation à {reducedCeiling} au plus.", $values));
		}

		$text = s("La dotation de {dotation} à la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes dépasse le plafond de {ceiling} (article 73 A du code général des impôts). Ce plafond est de {base} par exercice, multiplié par le nombre d'associés exploitants d'un GAEC ou d'une EARL, quatre au plus.", $values);

		if($gap['reduction'] > 0) {
			$text .= ' '.s("Sans engagement contractuel pluriannuel de vente à la clôture, il est réduit de {reduction} %, à {reducedCeiling}.", $values);
			return $text.$this->getGesture(s("Ramenez la dotation à {ceiling} au plus, ou à {reducedCeiling} sans cet engagement.", $values));
		}

		return $text.$this->getGesture(s("Ramenez la dotation à {ceiling} au plus.", $values));

	}

	/**
	 * Un bien cédé, acheté au micro ou au livre des recettes et mis en service au réel : les deux dates sont à
	 * relire.
	 */
	protected function getStartRealText(array $gap): string {

		return s("L'achat de {description} date du {acquisitionDate}, pendant un exercice au micro ou au livre des recettes, et sa mise en service du {startDate}, pendant un exercice au réel. Aucun amortissement réputé n'est compté avant la mise en service.", [
			'description' => encode($gap['description']),
			'acquisitionDate' => \util\DateUi::numeric($gap['acquisitionDate'], \util\DateUi::DATE),
			'startDate' => \util\DateUi::numeric($gap['startDate'], \util\DateUi::DATE),
		]).$this->getGesture(s("Vérifiez sa date sur la fiche."));

	}

	protected function getIndemnityDepositedText(array $gap): string {

		return s("L'indemnité du sinistre de {description}, survenu le {lossDate}, a été accordée par l'assureur le {date}. La cession entière de ce bien est constatée à cette date, donc dans cette liasse, alors que la liasse déposée pour l'exercice de la sortie comporte déjà une cession de ce bien.", [
			'description' => encode($gap['description']),
			'date' => \util\DateUi::numeric($gap['date'], \util\DateUi::DATE),
			'lossDate' => \util\DateUi::numeric($gap['lossDate'], \util\DateUi::DATE),
		]).$this->getGesture(s("Rectifiez la liasse de l'exercice de la sortie pour n'y déclarer que la valeur nette en FP."));

	}

	protected function getRegisterText(array $gap): string {

		$arguments = ['accounts' => implode(', ', $gap['classes'])];

		if($gap['isEmpty']) {
			return p(
				"Il y a un montant au compte {accounts}, mais le registre des immobilisations n'a aucune fiche sur ce compte. Les cases de l'actif immobilisé suivent les écritures.",
				"Il y a un montant aux comptes {accounts}, mais le registre des immobilisations n'a aucune fiche sur ces comptes. Les cases de l'actif immobilisé suivent les écritures.",
				count($gap['classes']),
				$arguments
			);
		}

		return p(
			"Le registre des immobilisations et les écritures diffèrent sur le compte {accounts}. Les cases de l'actif immobilisé suivent les écritures.",
			"Le registre des immobilisations et les écritures diffèrent sur les comptes {accounts}. Les cases de l'actif immobilisé suivent les écritures.",
			count($gap['classes']),
			$arguments
		);

	}

	protected function getTitleProvisionText(string $key, array $gap): string {

		$arguments = [
			'register' => \util\TextUi::money($gap['register'], precision: 0),
			'account' => \util\TextUi::money($gap['account'], precision: 0),
		];

		return match($key) {
			FixedAssetLib::PROVISION_DOTATION => s("Les dotations pour dépréciation inscrites sur les fiches des immobilisations financières ({register}) et le compte 6866 ({account}) diffèrent.", $arguments).' '.s("L'écart disparaîtra une fois la clôture faite, quand la dotation sera passée au compte 6866. La dotation sera alors comptée à la fois dans la moins-value à long terme réintégrée en FP et dans les charges financières de FG."),
			FixedAssetLib::PROVISION_RECOVERY => s("Les reprises de dépréciation inscrites sur les fiches des immobilisations financières ({register}) et le compte 7866 ({account}) diffèrent.", $arguments).' '.s("L'écart disparaîtra une fois la clôture faite, quand la reprise sera passée au compte 7866. La reprise sera alors comptée à la fois dans la plus-value à long terme déduite en FR et dans les produits financiers de FE."),
		};

	}

	protected function getExcessText(string $key, array $gap): string {

		$arguments = [
			'register' => \util\TextUi::money($gap['register'], precision: 0),
			'account' => \util\TextUi::money($gap['account'], precision: 0),
		];

		$text = match($key) {
			'dotation' => s("Les dotations aux amortissements dérogatoires du registre ({register}) et celles du compte 145 ({account}) diffèrent.", $arguments),
			'recovery' => s("Les reprises d'amortissements dérogatoires du registre ({register}) et celles du compte 145 ({account}) diffèrent.", $arguments),
		};

		return $gap['isRounding'] ? $text.' '.$this->getRoundingText() : $text;

	}

	protected function getTotalsText(string $code, array $gap): string {

		$arguments = [
			'code' => TaxReturnUi::getCode($code),
			'value' => \util\TextUi::money((int)$gap['value'], precision: 0),
		];

		// Y7 : les deux cases du résultat se comparent au résultat calculé, les autres totaux à leurs cases
		if(in_array($code, ['FS', 'FT', '2143-'.Form2143_2026Lib::RESULT_PROFIT, '2143-'.Form2143_2026Lib::RESULT_LOSS], TRUE)) {
			return $this->getResultTotalText($arguments, $gap['fiscal']);
		}

		return s("Le total {code} est saisi manuellement à {value}, alors que ses cases donnent {computed}.", $arguments + [
			'computed' => \util\TextUi::money((int)$gap['computed'], precision: 0),
		]);

	}

	// Y7 : FS et FT se vident l'une l'autre, donc la case saisie se compare au résultat que donne le calcul
	protected function getResultTotalText(array $arguments, ?int $fiscal): string {

		if($fiscal === NULL) {
			return s("{code} est saisie manuellement à {value}, alors que l'exercice n'a aucune écriture.", $arguments);
		} else if($fiscal > 0) {
			return s("{code} est saisie manuellement à {value}, alors que le calcul donne un bénéfice de {fiscal}.", $arguments + ['fiscal' => \util\TextUi::money($fiscal, precision: 0)]);
		} else if($fiscal < 0) {
			return s("{code} est saisie manuellement à {value}, alors que le calcul donne un déficit de {fiscal}.", $arguments + ['fiscal' => \util\TextUi::money(-$fiscal, precision: 0)]);
		} else {
			return s("{code} est saisie manuellement à {value}, alors que le calcul donne un résultat nul.", $arguments);
		}

	}

	protected function getGeneralExpensesText(string $code, array $gap): string {

		$arguments = [
			'computed' => \util\TextUi::money($gap['computed'], precision: 0),
			'threshold' => \util\TextUi::money($gap['threshold'], precision: 0),
			'value' => \util\TextUi::money($gap['value'], precision: 0),
		];

		return match($code) {
			DeclarationLib::GIFTS => s("Les cadeaux du compte 6234 dépassent le seuil de {threshold}, alors que leur case du cadre G est saisie à {value}.", $arguments),
			DeclarationLib::RECEPTIONS => s("Les frais de réception du compte 6257 dépassent le seuil de {threshold}, alors que leur case du cadre G est saisie à {value}.", $arguments),
		};

	}

	protected function getCompensationText(array $gap): string {

		$arguments = [
			'compensations' => \util\TextUi::money($gap['compensations'], precision: 0),
			'fm' => \util\TextUi::money($gap['fm'], precision: 0),
		];

		if($gap['compensations'] === 0) {
			return s("Les appointements statutaires des associés ne sont pas saisis, alors que FM réintègre {fm}.", $arguments);
		} else if($gap['fm'] === 0) {
			return s("Les appointements statutaires des associés sont de {compensations}, alors que FM ne réintègre rien.", $arguments);
		} else {
			return s("Les appointements statutaires des associés sont de {compensations}, alors que FM réintègre {fm}.", $arguments);
		}

	}

	/**
	 * Le plafond annuel de CGI 73 I-1, puis la durée d'un exercice qui ne fait pas douze mois, et pour un GAEC ou une
	 * EARL le nombre d'associés exploitants retenu. Ce nombre est nommé même à 1, avec l'invitation à le vérifier : le
	 * formulaire d'exercice a longtemps posé 1 sans le demander hors GAEC.
	 */
	protected function getDepCeilingText(array $gap): string {

		$h = s("La déduction pour épargne de précaution ({dep}) dépasse son plafond annuel de {ceiling}, fixé par l'article 73 du code général des impôts selon le bénéfice.", [
			'dep' => \util\TextUi::money($gap['dep'], precision: 0),
			'ceiling' => \util\TextUi::money($gap['ceiling'], precision: 0),
		]);

		if($gap['associates'] !== NULL) {
			$h .= ' '.p("Ce plafond est calculé pour {value} associé exploitant.", "Ce plafond est calculé pour {value} associés exploitants.", $gap['associates']).$this->getGesture(s("Vérifiez ce nombre en modifiant l'exercice comptable."));
		}

		if($gap['months'] !== 12) {
			$h .= ' '.s("Il est ramené à la durée de l'exercice, {value} mois.", $gap['months']);
		}

		return $h;

	}

	/**
	 * Une DEP dont le plafond annuel ne se calcule pas (DeclarationLib::getDepUncheckedGap()). La phrase vaut pour une
	 * année passée comme pour une année dont les montants ne sont pas parus : elle ne dit donc pas « pas encore ».
	 */
	protected function getDepUncheckedText(array $gap): string {

		$dep = \util\TextUi::money($gap['dep'], precision: 0);

		if($gap['isYearMissing']) {
			return s("La déduction pour épargne de précaution ({dep}) n'est pas comparée à son plafond annuel. Les montants applicables à un exercice clos en {year} ne sont pas enregistrés dans {siteName}.", ['dep' => $dep, 'year' => $gap['year']])
				.$this->getGesture(s("Vérifiez ce plafond à l'article 73 du code général des impôts, dans sa version applicable aux exercices clos en {year}.", ['year' => $gap['year']]));
		}

		return s("La déduction pour épargne de précaution ({dep}) n'est pas comparée à son plafond annuel. Ce plafond dépend du nombre d'associés exploitants, qui n'est pas renseigné sur l'exercice.", ['dep' => $dep])
			.$this->getGesture(s("Renseignez ce nombre en modifiant l'exercice comptable."));

	}

	/**
	 * Au plan agricole, le compte 658 porte aussi d'autres charges, déductibles : la phrase reste au conditionnel.
	 */
	protected function getPenaltiesText(array $gap, array $descriptions, string $case): string {

		return p("{amount} de charges sont enregistrées sur le compte {accounts}. S'il s'agit d'amendes ou de pénalités, non déductibles, réintégrez-les en {case} (article 39, 2 du CGI).", "{amount} de charges sont enregistrées sur les comptes {accounts}. S'il s'agit d'amendes ou de pénalités, non déductibles, réintégrez-les en {case} (article 39, 2 du CGI).",
			count($gap['accounts']),
			['accounts' => $this->getAccounts(array_keys($gap['accounts']), $descriptions), 'amount' => \util\TextUi::money($gap['amount'], precision: 0), 'case' => $case]
		);

	}

	// BOI-BA-BASE-30-10-30 § 50 : l'abattement est plafonné au bénéfice, il ne constate aucun déficit
	protected function getYoungFarmerText(array $gap): string {

		$arguments = [
			'allowance' => \util\TextUi::money($gap['allowance'], precision: 0),
			'before' => \util\TextUi::money($gap['before'], precision: 0),
		];

		if($gap['before'] <= 0) {
			return s("Un abattement en faveur des jeunes agriculteurs de {allowance} est saisi en ligne e, alors que l'exercice n'a pas de bénéfice auquel l'appliquer.", $arguments);
		} else {
			return s("L'abattement en faveur des jeunes agriculteurs ({allowance}) dépasse le bénéfice auquel il s'applique ({before}), alors qu'il ne peut pas créer de déficit.", $arguments);
		}

	}

	/**
	 * Y8 : un calcul vide, lors de la saisie ou aujourd'hui, n'est pas un calcul nul. Il ne se chiffre donc
	 * jamais, ici comme dans getResultChangedText(), et un calcul qui vaut 0 garde sa comparaison chiffrée.
	 */
	protected function getChangedText(array $control): string {

		$gap = $control['gap'];
		$case = $control['case'];
		$label = $this->getCaseLabel($case, $control['key']);

		if($case === ShareLib::RESULT) {
			return $this->getResultChangedText($control['associate'], (int)$gap['value'], $gap['to'], $gap['from'], $label);
		}

		// Un montant se lit en euros, une surface, un effectif ou un texte comme dans sa case
		if($gap['isAmount']) {
			$format = fn(int|string|null $value) => \util\TextUi::money((int)$value, precision: 0);
		} else {
			$format = fn(int|string|null $value) => $this->getCaseValue($case, $value);
		}

		$arguments = [
			'label' => $label,
			'value' => $format($gap['value']),
		];

		if($gap['from'] !== NULL) {
			$arguments['from'] = $format($gap['from']);
		}

		if($control['associate']->notEmpty()) {

			$arguments['name'] = encode($control['associate']->getName());

			if($gap['from'] === NULL) {
				return s("La case « {label} » de {name} est saisie manuellement à {value}, et son calcul a changé depuis (il était vide lors de la saisie).", $arguments);
			} else if($gap['to'] === NULL) {
				return s("La case « {label} » de {name} est saisie manuellement à {value}, et le calcul est maintenant vide ({from} lors de la saisie).", $arguments);
			} else {
				return s("La case « {label} » de {name} est saisie manuellement à {value}, et son calcul a changé depuis ({from} lors de la saisie).", $arguments);
			}

		}

		if($gap['from'] === NULL) {
			return s("La case « {label} » est saisie manuellement à {value}, et son calcul a changé depuis (il était vide lors de la saisie).", $arguments);
		} else if($gap['to'] === NULL) {
			return s("La case « {label} » est saisie manuellement à {value}, et le calcul est maintenant vide ({from} lors de la saisie).", $arguments);
		} else {
			return s("La case « {label} » est saisie manuellement à {value}, et son calcul a changé depuis ({from} lors de la saisie).", $arguments);
		}

	}

	/**
	 * Une valeur qui n'est pas un montant, telle que sa case l'affiche.
	 */
	protected function getCaseValue(string $case, int|string|null $value): string {

		if(array_key_exists($case, DeclarationLib::CASES)) {
			return new DeclarationUi()->getValue($case, $value, '0');
		}

		return new ResultUi()->getValue($case, $value, '0');

	}

	protected function getResultChangedText(Associate $eAssociate, int $value, ?int $to, ?int $from, string $label): string {

		$arguments = [
			'label' => $label,
			'name' => encode($eAssociate->getName()),
			'value' => \util\TextUi::money(abs($value), precision: 0),
		];

		if($to !== NULL) {
			$arguments['to'] = \util\TextUi::money(abs($to), precision: 0);
		}

		if($from !== NULL) {
			$arguments['from'] = \util\TextUi::money(abs($from), precision: 0);
		}

		if($to === NULL) {

			if($value < 0 and $from < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors qu'il n'y a plus de bénéfice ni de déficit à répartir en page 1, et que son calcul donnait un déficit de {from} lors de la saisie.", $arguments);
			} else if($value < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors qu'il n'y a plus de bénéfice ni de déficit à répartir en page 1, et que son calcul donnait un bénéfice de {from} lors de la saisie.", $arguments);
			} else if($from < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors qu'il n'y a plus de bénéfice ni de déficit à répartir en page 1, et que son calcul donnait un déficit de {from} lors de la saisie.", $arguments);
			} else {
				return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors qu'il n'y a plus de bénéfice ni de déficit à répartir en page 1, et que son calcul donnait un bénéfice de {from} lors de la saisie.", $arguments);
			}

		}

		if($from === NULL) {

			if($value < 0 and $to < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (il n'y avait ni bénéfice ni déficit en page 1 lors de la saisie).", $arguments);
			} else if($value < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (il n'y avait ni bénéfice ni déficit en page 1 lors de la saisie).", $arguments);
			} else if($to < 0) {
				return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (il n'y avait ni bénéfice ni déficit en page 1 lors de la saisie).", $arguments);
			} else {
				return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (il n'y avait ni bénéfice ni déficit en page 1 lors de la saisie).", $arguments);
			}

		}

		if($value < 0 and $to < 0 and $from < 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (un déficit de {from} lors de la saisie).", $arguments);
		} else if($value < 0 and $to < 0 and $from >= 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (un bénéfice de {from} lors de la saisie).", $arguments);
		} else if($value < 0 and $to >= 0 and $from < 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (un déficit de {from} lors de la saisie).", $arguments);
		} else if($value < 0 and $to >= 0 and $from >= 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un déficit de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (un bénéfice de {from} lors de la saisie).", $arguments);
		} else if($value >= 0 and $to < 0 and $from < 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (un déficit de {from} lors de la saisie).", $arguments);
		} else if($value >= 0 and $to < 0 and $from >= 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un déficit de {to} (un bénéfice de {from} lors de la saisie).", $arguments);
		} else if($value >= 0 and $to >= 0 and $from < 0) {
			return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (un déficit de {from} lors de la saisie).", $arguments);
		} else {
			return s("La case « {label} » de {name} est saisie manuellement à un bénéfice de {value}, alors que son calcul donne aujourd'hui un bénéfice de {to} (un bénéfice de {from} lors de la saisie).", $arguments);
		}

	}

	public function getCaseLabel(string $case, ?string $key): string {

		if(array_key_exists($case, ShareLib::CODES)) {
			return new ShareUi()->getLabel($case);
		}

		if(array_key_exists($case, DeclarationLib::CASES)) {
			return new DeclarationUi()->getCaseLabel($case);
		}

		if(array_key_exists($case, ResultLib::CASES) or $key !== NULL) {
			return new ResultUi()->getCaseLabel($case, $key);
		}

		return new TaxReturnUi()->getCaseLabel($case);

	}

	protected function getBalanceText(array $gap, array $descriptions): string {

		$text = s("L'actif et le passif diffèrent au-delà des arrondis ({assets} contre {liabilities}).", $this->getBalanceArguments($gap));

		if($gap['accounts'] === []) {
			return $text;
		}

		return $text.' '.p("Le solde du compte {accounts} n'entre dans aucune case.", "Les soldes des comptes {accounts} n'entrent dans aucune case.",
			count($gap['accounts']),
			['accounts' => $this->getAccountBalances($gap['accounts'], $descriptions)]
		).$this->getGesture(p("Ventilez-le sur un compte plus précis, qui a sa case.", "Ventilez-les sur des comptes plus précis, qui ont chacun leur case.", count($gap['accounts'])));

	}

	protected function getBalanceArguments(array $gap): array {

		return [
			'assets' => \util\TextUi::money($gap['assets'], precision: 0),
			'liabilities' => \util\TextUi::money($gap['liabilities'], precision: 0),
		];

	}

	/**
	 * e7 : les parts se lisent en sous-colonnes bénéfice et déficit, le texte nomme donc le côté où tombe leur
	 * somme quand il n'est pas celui de la ligne 5.
	 */
	protected function getSharesResultText(array $gap): string {

		$arguments = $this->getSharesResultArguments($gap);

		if($gap['base'] < 0) {

			if($gap['total'] > 0) {
				return s("Les parts des associés font un bénéfice de {total}, pour un déficit de {base} en ligne 5 de la page 1.", $arguments);
			} else {
				return s("Les parts du déficit des associés sont de {total}, pour un déficit de {base} en ligne 5 de la page 1.", $arguments);
			}

		} else if($gap['total'] < 0) {
			return s("Les parts des associés font un déficit de {total}, pour un bénéfice de {base} en ligne 5 de la page 1.", $arguments);
		} else {
			return s("Les parts du bénéfice des associés sont de {total}, pour un bénéfice de {base} en ligne 5 de la page 1.", $arguments);
		}

	}

	protected function getSharesResultArguments(array $gap): array {

		return [
			'total' => \util\TextUi::money(abs($gap['total']), precision: 0),
			'base' => \util\TextUi::money(abs($gap['base']), precision: 0),
		];

	}

	protected function getRoundingText(): string {
		return s("L'écart vient des arrondis, chaque case étant arrondie à l'euro.");
	}

	protected function getPercent(float $value): string {
		return \util\TextUi::number($value, (floor($value) === $value) ? 0 : 2);
	}

	/**
	 * Chaque compte avec son solde, quand d'autres comptes que ceux-là peuvent aussi contribuer au montant du contrôle.
	 */
	protected function getAccountBalances(array $balances, array $descriptions): string {

		$items = [];

		foreach($balances as $accountLabel => $balance) {
			$items[] = s("{account} ({value})", ['account' => encode(trim($accountLabel.' '.$descriptions[(string)$accountLabel])), 'value' => \util\TextUi::money(abs($balance))]);
		}

		return $this->getList($items);

	}

	/**
	 * Des comptes avec leur libellé, comme la table des comptes non classés.
	 */
	protected function getAccounts(array $accountLabels, array $descriptions): string {
		return $this->getList(array_map(fn($accountLabel) => encode(trim($accountLabel.' '.$descriptions[(string)$accountLabel])), $accountLabels));
	}

	protected function getList(array $items): string {

		$last = array_pop($items);

		return ($items === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $items), 'last' => $last]);

	}

}
?>
