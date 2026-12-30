<?php
namespace bank;

/**
 * Rapproche les opérations bancaires d'une structure des écritures de banque qu'un import FEC a déjà
 * passées, quand la banque a été importée dans OTF sur la même période que le FEC du cabinet.
 *
 * Le rattachement de l'écran ne convient pas : il crée toujours sa propre contrepartie 512
 * (OperationLib::createBankOperationFromCashflow()), alors que l'écriture importée porte déjà celle du
 * cabinet. La banque serait doublée. On passe donc par CashflowLib::attach() sans contrepartie : le
 * groupe garde son hash et sa lettre d'import FEC, chaque ligne est liée à l'opération bancaire, qui
 * passe en ALLOCATED, comme après le geste de l'écran. C'est aussi ce qui ouvre ce rattachement à
 * l'engagement, que l'écran ferme : aucune pièce de banque n'y est créée. La ligne ne prend la date de
 * la banque comme date de règlement que si elle n'a ni date de validation ni date de règlement, et
 * reste sinon telle quelle (OperationLib::attachOperationsToCashflow()).
 *
 * Appariement : même montant signé (débit 512 = entrée d'argent), date à DAYS jours de calendrier au plus,
 * l'écart le plus faible d'abord. Une écriture n'est retenue que si elle porte une seule ligne 512, ou une seule sur
 * le compte d'une banque de la structure, et n'est encore rattachée à rien ; une opération bancaire, que si
 * elle est en attente et sans écriture. Une ligne sur le compte d'une autre banque active ne s'apparie pas : chaque
 * banque a son compte (PCG, art. 1215-51). Celle qui est sur un compte qu'aucune banque active ne porte s'apparie
 * encore, le cabinet ayant pu tenir cette banque sous un autre numéro, mais après toutes celles qui sont au compte de
 * la banque de l'opération, même plus éloignées. Un couple qu'un autre appariement aussi bon ne contient pas est signalé
 * à égalité (matchComponent()) : les candidats sont interchangeables pour la banque, pas forcément pour la contrepartie.
 * Celui que la date contredit l'est aussi (getUncontested()).
 * Il porte les écritures entre lesquelles la structure choisit à l'écran (ImportLib::attachTie()).
 *
 * Aucun auteur, comme un import FEC que la file traite : les rattachements et le journal des
 * événements sont écrits sans utilisateur en ligne.
 *
 * `unlocked` prend aussi les pièces importées puis déverrouillées pour que la structure les corrige :
 * le déverrouillage leur donne la lettre de saisie sans auteur. Rattachée sans contrepartie, une telle
 * pièce garde cette lettre, comme une saisie faite à la main, et la dissociation laisse sa ligne 512 en
 * place (OperationLib::unlinkCashflow()).
 *
 * Appelé par le script bank/configure/attachFec, qui en imprime l'appariement, et par la file après un
 * import FEC dont la structure a demandé le rapprochement (ImportLib::attachByTask()), qui laisse en
 * attente les couples à égalité.
 */
class FecAttachLib {

	const DAYS = 5;

	// Les nœuds visités au plus par l'énumération d'une composante (matchComponent()), comptés après la coupe.
	// Sans la sortie anticipée, la composante complète de 8 opérations et 8 lignes en visite 109 601, celle de
	// 9 et 9 près d'un million.
	const NODES = 200000;

	/**
	 * L'appariement d'un exercice, sans rien écrire.
	 *
	 * @return array{
	 *   candidates: int,
	 *   skipped: int,
	 *   cCashflow: \Collection,
	 *   matched: array<int, array{eCashflow: Cashflow, eOperation: \journal\Operation, gap: int, tie: bool, choices: list<\journal\Operation>}>,
	 *   unmatched: list<Cashflow>,
	 *   total: float
	 * }
	 */
	public static function match(\financialYear\FinancialYear $eFinancialYear, bool $unlocked = FALSE): array {

		$hashCondition = $unlocked ?
			'(m1.hash LIKE \'%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT.'\' OR (m1.hash LIKE \'%'.\journal\JournalSetting::HASH_LETTER_WRITE.'\' AND m1.createdBy IS NULL))' :
			'm1.hash LIKE \'%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT.'\'';

		// Les lignes 512 des écritures importées que rien ne rapproche encore. Modèle dédié : sur le
		// singleton, le join survivrait à la requête.
		$cOperationBank = new \journal\OperationModel()
			->select(['id', 'hash', 'financialYear', 'date', 'accountLabel', 'type', 'amount', 'description', 'document'])
			->join(\journal\OperationCashflow::model(), 'm1.id = m2.operation', 'LEFT')
			->where('m2.operation IS NULL')
			->where('m1.financialYear', $eFinancialYear['id'])
			->where($hashCondition)
			->where('m1.accountLabel', 'LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->where('m1.isOpening', FALSE)
			->getCollection();

		$groups = [];

		foreach($cOperationBank as $eOperation) {
			$groups[$eOperation['hash']][] = $eOperation;
		}

		// Le compte d'une banque se compare par sa classe : le cabinet écrit 51200000 ce que la banque déclare 512.
		// Toutes les banques y sont, désactivées ou en cours de connexion comprises : dans une pièce à plusieurs lignes
		// 512, leur numéro désigne encore une banque et non un compte de transit
		$cBankAccount = BankAccount::model()
			->select(['accountNumber', 'status'])
			->whereAccountNumber('!=', NULL)
			->getCollection();

		$getClasses = fn(\Collection $cBankAccount) => array_map(BankAccountLib::getClass(...), $cBankAccount->getColumn('accountNumber'));

		$bankClasses = $getClasses($cBankAccount);

		// Pour écarter les lignes d'une autre banque, le numéro d'une banque désactivée est libre, comme à l'import
		// (ImportLib::getLotBankAccounts()) : la structure a pu la remplacer par une autre, dont le cabinet a passé
		// les lignes sous ce numéro
		$bankClassesActive = $getClasses($cBankAccount->find(fn(BankAccount $eBankAccount) => $eBankAccount['status'] === BankAccount::ACTIVE));

		$candidates = [];
		$skipped = 0;

		foreach($groups as $hash => $operations) {

			// Une pièce peut porter un compte de transit en 512 à côté de la banque, comme un versement
			// Square passé en 51200000 contre 51200001. Elle reste rapprochable par sa seule ligne sur le
			// compte d'une banque de la structure ; au-delà, l'opération bancaire ne désigne pas de ligne.
			if(count($operations) > 1) {
				$operations = array_values(array_filter($operations, fn($eOperation) => in_array(BankAccountLib::getClass($eOperation['accountLabel']), $bankClasses, TRUE)));
			}

			if(count($operations) !== 1) {
				$skipped++;
				continue;
			}

			$eOperation = $operations[0];

			$candidates[$hash] = [
				'eOperation' => $eOperation,
				'bankClass' => BankAccountLib::getClass($eOperation['accountLabel']),
				'amount' => round($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount'], 2),
			];

		}

		// Une opération dont le relevé attend son compte n'est pas rapprochée, comme à l'écran
		// (Cashflow::acceptReconciliate()) : elle peut encore être écartée comme doublon quand il est choisi
		$cCashflow = new CashflowModel()
			->select(Cashflow::getSelection())
			->join(\journal\OperationCashflow::model(), 'm1.id = m2.cashflow', 'LEFT')
			->where('m2.cashflow IS NULL')
			->where('m1.account IS NOT NULL')
			->where('m1.status', Cashflow::WAITING)
			->where('m1.date', '>=', $eFinancialYear['startDate'])
			->where('m1.date', '<=', $eFinancialYear['endDate'])
			->sort(['m1.date' => SORT_ASC, 'm1.id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		// Tous les couples possibles, l'écart de date le plus faible d'abord : un appariement glouton dans
		// l'ordre des dates laisserait une écriture prendre l'opération voisine de même montant. Le rang est cet écart,
		// repoussé derrière tous les autres pour une ligne qui n'est pas au compte de la banque de l'opération : sur un
		// compte qu'aucune banque active ne porte, ce peut être un compte de transit. Elle reste un couple possible, sans
		// quoi une opération dont la ligne de banque revient à une autre perdrait la sienne.
		$pairs = [];

		foreach($cCashflow as $eCashflow) {

			$bankClass = self::getBankClass($eCashflow['account']);
			$bankClassesOther = self::getOtherBankClasses($eCashflow['account'], $bankClassesActive);

			foreach($candidates as $hash => $candidate) {

				if($candidate['amount'] !== round($eCashflow['amount'], 2)) {
					continue;
				}

				if(in_array($candidate['bankClass'], $bankClassesOther, TRUE)) {
					continue;
				}

				// En jours de calendrier : une différence d'horodatages qui enjambe un changement d'heure ne tombe pas
				// sur un nombre entier, et 5 jours y deviennent 5,04
				$gap = new \DateTime($eCashflow['date'])->diff(new \DateTime($candidate['eOperation']['date']))->days;

				if($gap > self::DAYS) {
					continue;
				}

				$pairs[] = [
					'cashflow' => $eCashflow['id'],
					'hash' => $hash,
					'gap' => $gap,
					'rank' => ($candidate['bankClass'] === $bankClass) ? $gap : $gap + self::DAYS + 1,
				];

			}

		}

		usort($pairs, fn($a, $b) => [$a['rank'], $a['cashflow'], $a['hash']] <=> [$b['rank'], $b['cashflow'], $b['hash']]);

		$pairsMatched = [];

		foreach(self::getComponents($pairs) as $pairsComponent) {
			$pairsMatched += self::matchComponent($pairsComponent);
		}

		// Au-delà de la dernière écriture importée, une opération sans écriture est la saisie à venir de
		// la structure, pas un défaut d'appariement.
		$lastDate = max(array_map(fn(array $candidate) => $candidate['eOperation']['date'], $candidates) ?: ['']);

		$matched = [];
		$unmatched = [];
		$total = 0.0;

		foreach($cCashflow as $eCashflow) {

			if(isset($pairsMatched[$eCashflow['id']])) {

				$pair = $pairsMatched[$eCashflow['id']];

				$matched[$eCashflow['id']] = [
					'eCashflow' => $eCashflow,
					'eOperation' => $candidates[$pair['hash']]['eOperation'],
					'gap' => $pair['gap'],
					'tie' => $pair['tie'],
					'choices' => array_map(fn(string $hash) => $candidates[$hash]['eOperation'], $pair['choices']),
				];

				$total += $eCashflow['amount'];

			} else if($eCashflow['date'] <= $lastDate) {
				$unmatched[] = $eCashflow;
			}

		}

		return [
			'candidates' => count($candidates),
			'skipped' => $skipped,
			'cCashflow' => $cCashflow,
			'matched' => $matched,
			'unmatched' => $unmatched,
			'total' => $total,
		];

	}

	/** La classe du compte de la banque, NULL quand elle n'a pas de numéro. */
	private static function getBankClass(BankAccount $eBankAccount): ?string {
		return ($eBankAccount['accountNumber'] === NULL) ? NULL : BankAccountLib::getClass($eBankAccount['accountNumber']);
	}

	/**
	 * Les classes des autres banques actives. Deux banques au même numéro n'en font qu'une. Une banque sans numéro les
	 * écarte toutes : une ligne au compte d'une banque numérotée désigne cette banque, et rien ne dit que la sienne y
	 * soit passée.
	 *
	 * @param list<string> $bankClassesActive
	 * @return list<string>
	 */
	private static function getOtherBankClasses(BankAccount $eBankAccount, array $bankClassesActive): array {
		return array_values(array_diff($bankClassesActive, [self::getBankClass($eBankAccount)]));
	}

	/**
	 * Les couples possibles, groupés par composante : une composante réunit les opérations et les lignes
	 * reliées de proche en proche par un couple. L'ordre des couples est gardé dans chaque composante.
	 *
	 * @return list<list<array{cashflow: int, hash: string, gap: int, rank: int}>>
	 */
	private static function getComponents(array $pairs): array {

		$parents = [];

		$find = function(string $node) use(&$parents): string {

			while($parents[$node] !== $node) {
				$parents[$node] = $parents[$parents[$node]];
				$node = $parents[$node];
			}

			return $node;

		};

		foreach($pairs as $pair) {

			$cashflowNode = 'c'.$pair['cashflow'];
			$hashNode = 'h'.$pair['hash'];

			$parents[$cashflowNode] ??= $cashflowNode;
			$parents[$hashNode] ??= $hashNode;

			$parents[$find($cashflowNode)] = $find($hashNode);

		}

		$components = [];

		foreach($pairs as $pair) {
			$components[$find('c'.$pair['cashflow'])][] = $pair;
		}

		return array_values($components);

	}

	/**
	 * L'appariement glouton : chaque couple, dans l'ordre donné, est retenu si son opération et sa ligne
	 * sont encore libres.
	 *
	 * @return array<int, array{cashflow: int, hash: string, gap: int, rank: int}> les couples retenus, par opération
	 */
	private static function matchGreedy(array $pairs): array {

		$pairsMatched = [];
		$hashesMatched = [];

		foreach($pairs as $pair) {

			if(isset($pairsMatched[$pair['cashflow']]) or isset($hashesMatched[$pair['hash']])) {
				continue;
			}

			$pairsMatched[$pair['cashflow']] = $pair;
			$hashesMatched[$pair['hash']] = TRUE;

		}

		return $pairsMatched;

	}

	/**
	 * L'appariement d'une composante, chaque couple retenu marqué d'une égalité ou non.
	 *
	 * Un couple est sûr quand chaque appariement de sa composante au moins aussi bon que celui retenu le
	 * contient ; une composante trop grande pour être énumérée reste entière en attente. Un appariement est au
	 * moins aussi bon quand il compte plus de couples, ou autant pour une somme de rangs égale ou moindre. Les rangs
	 * ne se comparent pas un à un : la passe gloutonne retient le couple au plus petit rang, et deux opérations
	 * croisées par elle, à 0 et 2 jours de leur ligne, passeraient pour sûres quand chacune a la sienne à un jour.
	 * Un couple qu'un autre appariement au moins aussi bon laisse de côté ne doit son choix qu'à la passe gloutonne.
	 * Un couple que la date contredit n'est pas sûr non plus (`getUncontested()`).
	 *
	 * Les appariements sont tous énumérés : une recherche de chemins arrêtée au premier qui vaut manque le couple
	 * placé au milieu d'un autre chemin. La descente coupe toute branche qui ne peut plus compter autant de
	 * couples que l'appariement retenu : sans cette coupe, une longue chaîne d'un même montant hebdomadaire
	 * passerait la borne. Une composante qui la passe malgré la coupe reste entière en attente, sans qu'aucun de
	 * ses couples soit jugé.
	 *
	 * Un couple à égalité porte les lignes que son opération peut prendre, le rang le plus faible d'abord : celles
	 * de ses couples possibles, moins celles des couples sûrs des autres opérations, qu'aucun choix ne libère.
	 *
	 * @return array<int, array{cashflow: int, hash: string, gap: int, rank: int, tie: bool, choices: list<string>}>
	 */
	private static function matchComponent(array $pairsComponent): array {

		$pairsMatched = self::matchGreedy($pairsComponent);

		$hashesByCashflow = [];

		foreach($pairsComponent as $pair) {
			$hashesByCashflow[$pair['cashflow']][$pair['hash']] = $pair['rank'];
		}

		$search = [
			'cashflows' => array_keys($hashesByCashflow),
			'hashesByCashflow' => $hashesByCashflow,
			'ranksMatched' => array_column($pairsMatched, 'rank'),
			'sure' => array_map(fn(array $pair) => $pair['hash'], $pairsMatched),
			'nodes' => 0,
		];

		$complete = self::descend($search, 0, [], []);

		$sure = $complete ? self::getUncontested($search['sure'], $pairsComponent) : [];

		foreach(array_keys($pairsMatched) as $cashflowId) {

			$tie = (isset($sure[$cashflowId]) === FALSE);

			$pairsMatched[$cashflowId]['tie'] = $tie;
			$pairsMatched[$cashflowId]['choices'] = $tie ? array_values(array_diff(array_keys($hashesByCashflow[$cashflowId]), $sure)) : [];

		}

		return $pairsMatched;

	}

	/**
	 * Les couples sûrs, sauf ceux que la date contredit : une autre opération, sans couple sûr, est plus proche de la même
	 * ligne en jours, et ne passe derrière que parce que la ligne n'est pas au compte de sa banque. Le numéro d'une banque
	 * désactivée peut porter les lignes de celle qui l'a remplacée, et l'opération d'une banque sans numéro n'a aucun
	 * compte : ni le compte ni la date ne désigne alors l'opération à lui seul.
	 *
	 * @param array<int, string> $sure la ligne de chaque couple sûr, par opération
	 * @return array<int, string>
	 */
	private static function getUncontested(array $sure, array $pairsComponent): array {

		$pairsByHash = [];

		foreach($pairsComponent as $pair) {
			$pairsByHash[$pair['hash']][$pair['cashflow']] = $pair;
		}

		return array_filter($sure, function(string $hash, int $cashflowId) use($sure, $pairsByHash): bool {

			$pairSure = $pairsByHash[$hash][$cashflowId];

			foreach(array_diff_key($pairsByHash[$hash], $sure) as $pair) {

				if($pair['gap'] < $pairSure['gap'] and $pair['rank'] > $pairSure['rank']) {
					return FALSE;
				}

			}

			return TRUE;

		}, ARRAY_FILTER_USE_BOTH);

	}

	/**
	 * Les opérations de la composante, à partir de la position donnée, prennent chacune une ligne libre ou
	 * aucune. Chaque appariement complet au moins aussi bon que celui retenu retire des couples sûrs ceux qu'il
	 * ne contient pas.
	 *
	 * @param array<int, string> $matching la ligne prise, par opération
	 * @param list<int> $ranks les rangs des couples pris
	 * @return bool FALSE quand la descente passe la borne
	 */
	private static function descend(array &$search, int $position, array $matching, array $ranks): bool {

		// Aucune feuille de la branche ne compte autant de couples que l'appariement retenu
		if(count($ranks) + count($search['cashflows']) - $position < count($search['ranksMatched'])) {
			return TRUE;
		}

		if(++$search['nodes'] > self::NODES) {
			return FALSE;
		}

		// Plus aucun couple sûr : la suite de la descente ne changerait rien
		if($search['sure'] === []) {
			return TRUE;
		}

		if($position === count($search['cashflows'])) {

			if(self::isAsGood($ranks, $search['ranksMatched'])) {
				$search['sure'] = array_filter(
					$search['sure'],
					fn(string $hash, int $cashflowId) => ($matching[$cashflowId] ?? NULL) === $hash,
					ARRAY_FILTER_USE_BOTH
				);
			}

			return TRUE;

		}

		$cashflowId = $search['cashflows'][$position];

		foreach($search['hashesByCashflow'][$cashflowId] as $hash => $rank) {

			if(in_array($hash, $matching, TRUE)) {
				continue;
			}

			if(self::descend($search, $position + 1, $matching + [$cashflowId => $hash], [...$ranks, $rank]) === FALSE) {
				return FALSE;
			}

		}

		return self::descend($search, $position + 1, $matching, $ranks);

	}

	/**
	 * Un appariement aux rangs donnés est au moins aussi bon que celui retenu.
	 */
	private static function isAsGood(array $ranks, array $ranksMatched): bool {

		if(count($ranks) !== count($ranksMatched)) {
			return count($ranks) > count($ranksMatched);
		}

		return array_sum($ranks) <= array_sum($ranksMatched);

	}

	/**
	 * Rattache les couples d'un appariement rendu par match(), un couple par transaction.
	 *
	 * match() a lu les lignes 512 sans lien hors de toute transaction, et deux rapprochements du même
	 * exercice, la file et le script, peuvent lier la même ligne à deux opérations bancaires : la ligne
	 * d'écriture se verrouille donc elle-même, par son id, avant que son lien se relise. Le rattachement
	 * de l'écran ne la verrouille pas : arrivé après le commit d'un couple, il lie encore une écriture de
	 * la même pièce à une autre opération, comme deux écrans le peuvent entre eux.
	 *
	 * Toute clôture écrit la ligne de l'exercice : la clôture à l'écran, la refermeture et celle que joue un
	 * import. Chaque couple verrouille donc cette ligne avant sa première lecture, et une clôture attend le
	 * commit du couple, ou le couple celui de la clôture, dont il relit alors l'effet. L'exercice se
	 * verrouille avant la ligne d'écriture, dans l'ordre de la numérotation (OperationLib::lockWhere()) et de
	 * l'import : pris dans l'ordre inverse, les deux verrous se croiseraient en interblocage.
	 *
	 * Une ligne déjà liée lève NotExpectedAction avant toute écriture du couple, dans sa transaction, que
	 * l'appelant défait : un rollBack() ici viderait aussi la sienne. Les couples d'avant restent acquis, et
	 * la file rejoue la tâche, où match() ne reprend que ce qui est encore sans lien.
	 *
	 * Une ligne retirée entre match() et son verrou ne se rapproche pas : l'opération bancaire passerait au
	 * statut rapproché sans aucune écriture. Le couple se referme sans écrire et ne compte pas.
	 *
	 * @return int le nombre de couples écrits
	 */
	public static function attach(array $matching): int {

		$attached = 0;

		foreach($matching['matched'] as $match) {

			$eOperation = $match['eOperation'];

			\journal\Operation::model()->beginTransaction();

				// Avant toute lecture sans verrou, qui figerait l'instantané de la transaction, et avant la ligne
				// d'écriture, comme la numérotation et l'import
				\financialYear\FinancialYear::model()
					->whereId($eOperation['financialYear'])
					->getForUpdate();

				$eOperationLocked = \journal\Operation::model()
					->whereId($eOperation)
					->getForUpdate();

				if($eOperationLocked->empty()) {
					\journal\Operation::model()->commit();
					continue;
				}

				// Lecture verrouillée : l'appelant a pu figer l'instantané avant le verrou de l'exercice, et une ligne
				// liée depuis par une autre demande y paraîtrait encore libre
				if(\journal\OperationCashflow::model()->whereOperation($eOperation)->option('for-update')->exists()) {
					throw new \NotExpectedAction('Operation #'.$eOperation['id'].' already attached');
				}

				// Relue à chaque couple, après le verrou de l'exercice : la date de règlement ne s'écrit plus sur
				// un exercice qui vient d'être clos
				\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

				$cOperation = \journal\OperationLib::getOperationsForAttach([$eOperation['id']]);

				CashflowLib::attach($match['eCashflow'], $cOperation, new \thirdParty\ThirdParty(), createBankOperation: FALSE);

			\journal\Operation::model()->commit();

			$attached++;

		}

		return $attached;

	}

}
?>
