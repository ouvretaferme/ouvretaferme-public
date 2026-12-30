<?php
namespace taxReturn;

/**
 * Les contrôles de la liasse 2033 (ControlLib::getForm2033()), dans les decks de la 2139 : ce qui
 * change est le feuillet et la case où chacun mène, et la phrase des contrôles qui nomment une case.
 */
class Form2033ControlUi extends ControlUi {

	protected function getAnchor(array $control): array {

		// #tax-return-provisions est le 2139-E, que redessine updateProvisions
		return match($control['code']) {
			'excess' => ['d', '#tax-return-excess2033'],
			'unpriced', 'participationUndated', 'disposals', 'disposalTitles', 'disposalTitlesUnread' => ['c', '#tax-return-disposals2033'],
			'associatesMissing', 'sharesProfitShare', 'sharesCapitalShare' => ['f', '#tax-return-associates'],
			'subsidiaryMissing' => ['g', '#tax-return-subsidiaries'],
			'capitalUnsubdivided', 'naturalSharesLegal' => ['is', '#tax-return-corporate-tax'],
			default => parent::getAnchor($control),
		};

	}

	protected function getCaseAnchor(string $case, ?string $key): array {

		// Chaque rang de la 2065 n'a qu'une case, qui nomme son <tbody>
		if(array_key_exists($case, Form2065_2026Lib::CASES)) {
			return [str_starts_with($case, '2065bis-') ? 'bis' : 'p', '#tax-return-case-'.$case];
		}

		if(in_array($case, CorporateTaxLib::CASES, TRUE)) {
			return ['is', '#tax-return-case-'.$case];
		}

		$uiForm = new Form2033Ui();

		// Une case d'amortissement est la seconde colonne de la ligne de sa case brute, qui porte seule l'ancre
		$gross = array_search($case, Form2033_2026Lib::DEPRECIATIONS, TRUE);

		return [
			match($uiForm->getSheet($case)) {
				'2033-A' => 'a',
				'2033-B' => 'b',
				'2033-C' => 'c',
				'2033-D' => 'd',
				'2033-E' => 'e',
			},
			'#tax-return-case-'.(($gross === FALSE) ? $case : $gross)
		];

	}

	protected function getWhere(array $control): string {

		return match($control['code']) {
			'balance' => ($control['case'] === NULL) ? s("Comptes non classés") : s("2033-A, totaux généraux de l'actif et du passif"),
			'balanceRounding' => s("2033-A, totaux généraux de l'actif et du passif"),
			'cashAccounting', 'cashAccountingUnclosed' => s("2033-A, cases 068 et 166"),
			'unclassified', 'bondPremium' => s("Comptes non classés"),
			'register' => s("Registre des immobilisations"),
			'excess' => s("2033-D, amortissements dérogatoires"),
			'unpriced', 'participationUndated', 'disposals', 'disposalTitles', 'disposalTitlesUnread' => s("2033-C, cadre III"),
			'associatesMissing', 'sharesProfitShare', 'sharesCapitalShare' => s("2033-F, associés de l'exercice"),
			'subsidiaryMissing' => s("2033-G, filiales et participations"),
			'capitalUnsubdivided', 'naturalSharesLegal' => s("Impôt sur les sociétés, conditions du taux réduit"),
			default => $this->getCaseWhere($control['case'], $control['key']),
		};

	}

	/**
	 * Les montants de la 2065 et de l'impôt sur les sociétés entrent dans la comparaison avec le dépôt
	 * (TaxReturnLib::getCaseValues2033()) : leur cadre et leur libellé ne se lisent pas dans les feuillets du 2033.
	 */
	public function getCaseWhere(string $case, ?string $key): string {

		if(array_key_exists($case, Form2065_2026Lib::CASES)) {
			return new Form2065Ui()->getCaseWhere($case);
		}

		if(in_array($case, CorporateTaxLib::CASES, TRUE)) {
			return s("Impôt sur les sociétés");
		}

		return s("{sheet}, case {case}", ['sheet' => new Form2033Ui()->getSheet($case), 'case' => TaxReturnUi::getCode($case)]);

	}

	public function getCaseLabel(string $case, ?string $key): string {

		if(array_key_exists($case, Form2065_2026Lib::CASES)) {
			return new Form2065Ui()->getCaseLabel($case);
		}

		if(in_array($case, CorporateTaxLib::CASES, TRUE)) {
			return new CorporateTaxUi()->getCaseLabel($case);
		}

		return new Form2033Ui()->getCaseLabel($case);

	}

	protected function getText(array $control, array $descriptions): string {

		$gap = $control['gap'];

		return match($control['code']) {
			'bondPremium' => p("Le compte {accounts} n'est pas soldé. Les primes de remboursement des emprunts n'ont aucune case au 2033-A.", "Les comptes {accounts} ne sont pas soldés. Les primes de remboursement des emprunts n'ont aucune case au 2033-A.",
				count($gap),
				['accounts' => $this->getAccounts(array_keys($gap), $descriptions)]
			).$this->getGesture(s("Demandez à votre service des impôts des entreprises où les déclarer.")),
			'bare' => $this->getBareText($control['case'], $gap),
			'liaison' => p("Le compte de liaison {accounts} n'est pas soldé, et son solde est compté en 156 avec les emprunts et dettes assimilées.", "Les comptes de liaison {accounts} ne sont pas soldés, et leur solde est compté en 156 avec les emprunts et dettes assimilées.",
				count($gap),
				['accounts' => $this->getList(array_map(strval(...), array_keys($gap)))]
			).$this->getGesture(p("Soldez-le avant d'établir les comptes annuels.", "Soldez-les avant d'établir les comptes annuels.", count($gap))),
			'cashAccounting' => s("Vous tenez cette comptabilité en trésorerie, et vous saisirez vos créances et vos dettes à la date de clôture. D'ici là, les cases des clients (068), des fournisseurs (166) et des autres créances et dettes ne sont pas justes, et vous ne pouvez pas déposer la liasse."),
			'carryBack' => s("Le déficit reporté en arrière ({value}) ne peut dépasser ni le déficit de l'exercice ({deficit}), ni {ceiling} (article 220 quinquies du code général des impôts).", [
				'value' => \util\TextUi::money($gap['value'], precision: 0),
				'deficit' => \util\TextUi::money($gap['deficit'], precision: 0),
				'ceiling' => \util\TextUi::money($gap['ceiling'], precision: 0),
			]),
			'valueAddedDisposals' => s("La part des plus-values de cession rattachée à une activité normale et courante ({value}) dépasse la plus-value nette de cession de l'exercice ({gain}), dont elle n'est qu'une partie.", [
				'value' => \util\TextUi::money($gap['value'], precision: 0),
				'gain' => \util\TextUi::money($gap['gain'], precision: 0),
			]),
			'unpriced' => p("{value} cession du registre n'a pas de prix de cession, et sa plus-value ou sa moins-value n'est pas calculée au cadre III.", "{value} cessions du registre n'ont pas de prix de cession, et leur plus-value ou leur moins-value n'est pas calculée au cadre III.",
				$gap
			).$this->getGesture(p("Saisissez son prix sur sa fiche au registre des immobilisations.", "Saisissez leur prix sur leurs fiches au registre des immobilisations.", $gap)),
			'participationUndated' => p("{value} cession de titres de participation du registre n'a pas de date d'entrée. Sans elle, sa durée de détention n'est pas connue, et son résultat de cession n'est pas compté au cadre III.", "{value} cessions de titres de participation du registre n'ont pas de date d'entrée. Sans elle, leur durée de détention n'est pas connue, et leur résultat de cession n'est pas compté au cadre III.",
				$gap
			).$this->getGesture(p("Complétez sa fiche au registre des immobilisations.", "Complétez leurs fiches au registre des immobilisations.", $gap)),
			'disposals' => p(
				"{value} cession de l'exercice, écrite en {accounts}, n'a pas de fiche au registre des immobilisations, et sa valeur d'actif et ses amortissements ne sont pas connus. Créez sa fiche, sans laquelle une vente reste sans résultat au cadre III. Une mise au rebut est comptée en moins-value de sa valeur nette comptable.",
				"{value} cessions de l'exercice, écrites en {accounts}, n'ont pas de fiche au registre des immobilisations, et leur valeur d'actif et leurs amortissements ne sont pas connus. Créez leurs fiches, sans lesquelles une vente reste sans résultat au cadre III. Une mise au rebut est comptée en moins-value de sa valeur nette comptable.",
				$gap['count'],
				['accounts' => $this->getList($gap['accounts'])]
			),
			'disposalTitles' => p("{value} cession de titres, lue au compte 7671, n'a pas de fiche au registre. Sa plus-value ou sa moins-value est comptée à court terme, au taux normal. S'il s'agit de titres de participation détenus depuis deux ans au moins, créez leur fiche en 261 : leur plus-value passe alors au long terme, au taux de 0 %, et seule une quote-part de frais et charges de 12 % est imposée (case 330).", "{value} cessions de titres, lues au compte 7671, n'ont pas de fiche au registre. Leur plus-value ou leur moins-value est comptée à court terme, au taux normal. S'il s'agit de titres de participation détenus depuis deux ans au moins, créez leur fiche en 261 : leur plus-value passe alors au long terme, au taux de 0 %, et seule une quote-part de frais et charges de 12 % est imposée (case 330).",
				$gap['count']
			),
			'disposalTitlesUnread' => p("{value} cession de titres, lue au compte 7671, n'a pas de fiche au registre, et son prix ou sa valeur comptable est ambigu. Elle reste donc sans résultat au cadre III.", "{value} cessions de titres, lues au compte 7671, n'ont pas de fiche au registre, et leur prix ou leur valeur comptable est ambigu. Elles restent donc sans résultat au cadre III.",
				$gap
			).$this->getGesture(p("Créez sa fiche au registre des immobilisations.", "Créez leurs fiches au registre des immobilisations.", $gap)),
			'amortizationUnmatched' => s("L'amortissement de la ligne « {line} » à la fin de l'exercice diffère de {value} de celui du début, augmenté des dotations et diminué des sorties et reprises. Un virement d'un compte d'amortissement à un autre, ou une correction passée sans dotation, n'a aucune colonne au cadre II.", [
				'line' => new Form2033Ui()->getFixedAssetLine($control['case']),
				'value' => \util\TextUi::money(abs($gap), precision: 0),
			]).$this->getGesture(s("Expliquez alors la différence dans l'annexe.")),
			'associatesMissing' => s("Aucun associé n'est saisi pour cet exercice.").$this->getGesture(s("Ajoutez les associés pour remplir le 2033-F et savoir si le taux réduit de l'impôt sur les sociétés s'applique.")),
			'subsidiaryMissing' => p("Vous avez des titres au compte {accounts}, mais aucune filiale n'est saisie.", "Vous avez des titres aux comptes {accounts}, mais aucune filiale n'est saisie.",
				count($gap),
				['accounts' => $this->getAccounts(array_keys($gap), $descriptions)]
			).$this->getGesture(s("Si la société détient au moins 10 % du capital d'une autre société, déclarez-la au 2033-G.")),
			'cashAccountingUnclosed' => s("Vous tenez cette comptabilité en trésorerie et l'exercice n'est pas clos. Avant de déposer, saisissez vos créances et vos dettes à la date de clôture, sans lesquelles les cases des clients (068), des fournisseurs (166) et des autres créances et dettes ne sont pas justes."),
			'corporateTaxUncomputed' => $this->getCorporateTaxUncomputedText($gap),
			'capitalUnsubdivided' => p("Le capital est inscrit au compte {accounts}, sans distinction entre le capital appelé et versé et celui qui reste à verser. Le taux réduit de l'impôt sur les sociétés demande un capital entièrement libéré (article 219 du CGI, I, b).", "Le capital est inscrit aux comptes {accounts}, sans distinction entre le capital appelé et versé et celui qui reste à verser. Le taux réduit de l'impôt sur les sociétés demande un capital entièrement libéré (article 219 du CGI, I, b).",
				count($gap),
				['accounts' => $this->getList($gap)]
			).$this->getGesture(s("Si une part reste à verser, inscrivez-la au compte 1012, et le taux normal s'appliquera.")),
			'naturalSharesLegal' => p(
				"Les personnes physiques détiennent moins de 75 % du capital ou des droits aux bénéfices, et le taux normal s'applique à tout le bénéfice. L'associé {names} compte comme elles s'il remplit lui-même les conditions du taux réduit, son capital entièrement libéré et détenu pour 75 % au moins par des personnes physiques (article 219 du CGI, I, b). Le seuil serait alors atteint et le taux réduit s'appliquerait, mais ce cas n'est ni vérifié ni calculé.",
				"Les personnes physiques détiennent moins de 75 % du capital ou des droits aux bénéfices, et le taux normal s'applique à tout le bénéfice. Les associés {names} comptent comme elles quand ils remplissent eux-mêmes les conditions du taux réduit, leur capital entièrement libéré et détenu pour 75 % au moins par des personnes physiques (article 219 du CGI, I, b). Le seuil peut alors être atteint et le taux réduit s'appliquer, mais ce cas n'est ni vérifié ni calculé.",
				count($gap),
				['names' => $this->getList(array_map(encode(...), $gap))]
			),
			default => parent::getText($control, $descriptions),
		};

	}

	/**
	 * Pourquoi le cadre C1 de la 2065 reste vide sur un bénéfice (CorporateTaxLib::getReasons()).
	 */
	protected function getCorporateTaxUncomputedText(string $reason): string {

		return s("L'impôt sur les sociétés n'est pas calculé, et le bénéfice n'est pas réparti entre les deux taux au cadre C1 de la 2065.").match($reason) {
			CorporateTaxLib::CALENDAR_YEAR => ' '.s("L'exercice couvre une année civile au cours de laquelle aucun bilan n'a été établi.").$this->getGesture(s("Renseignez le cadre C1 lors du dépôt.")),
			// Ces trois raisons ne s'écrivent que par leur geste : sans phrase d'état, l'observateur les lit telles quelles
			CorporateTaxLib::ASSOCIATES_MISSING => ' '.s("Saisissez les associés au 2033-F."),
			CorporateTaxLib::SHARES_OVER => ' '.s("Les parts des associés du 2033-F dépassent 100 %, corrigez-les."),
			CorporateTaxLib::SHARES_INCOMPLETE => ' '.s("Complétez les parts des associés du 2033-F."),
		};

	}

	/**
	 * Un compte non subdivisé que le 2033-A range sans en connaître la nature (Form2033_2026Lib::BARE).
	 */
	protected function getBareText(string $case, array $accounts): string {

		$arguments = ['accounts' => $this->getList($accounts), 'case' => $case];

		if($case === '132') {
			return p("Le compte {accounts} n'est pas ventilé entre la réserve légale (1061), les réserves réglementées (1064) et les autres réserves (1068), son solde est donc compté en {case}, la case des autres réserves.", "Les comptes {accounts} ne sont pas ventilés entre la réserve légale (1061), les réserves réglementées (1064) et les autres réserves (1068), leur solde est donc compté en {case}, la case des autres réserves.",
				count($accounts),
				$arguments
			).$this->getGesture(p("Ventilez-le pour que chaque réserve aille à sa case.", "Ventilez-les pour que chaque réserve aille à sa case.", count($accounts)));
		}

		return p("Le compte {accounts} n'est pas ventilé par nature de bien, son solde est donc compté en {case} avec les amortissements des immobilisations corporelles.", "Les comptes {accounts} ne sont pas ventilés par nature de bien, leur solde est donc compté en {case} avec les amortissements des immobilisations corporelles.",
			count($accounts),
			$arguments
		).$this->getGesture(p("Ventilez-le pour que chaque montant aille à la catégorie de son bien, incorporel ou corporel.", "Ventilez-les pour que chaque montant aille à la catégorie de son bien, incorporel ou corporel.", count($accounts)));

	}

}
?>
