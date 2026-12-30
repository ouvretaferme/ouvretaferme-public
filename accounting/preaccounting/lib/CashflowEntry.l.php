<?php
namespace preaccounting;

/**
 * L'opération bancaire dont une écriture enregistre déjà l'argent, hors de l'import de ses règlements : celle d'un FEC
 * repris, ou une écriture saisie que la structure a rattachée à la banque. Le rapprochement ne le sait pas, et importer le
 * règlement écrirait la banque une seconde fois.
 *
 * L'état se calcule, il ne s'enregistre pas : une écriture dissociée ou supprimée rend le règlement à l'import. L'écran du
 * mois, la synthèse, la clôture et l'import le lisent tous ici.
 */
class CashflowEntryLib {

	// Ce que la pièce écrit en face de la banque
	const THIRD_PARTY = 'third-party';
	const CHECK = 'check'; // Les chèques à encaisser (5112)
	const CASH = 'cash'; // Un versement d'espèces (53)
	const RESULT = 'result'; // Un produit, une charge ou une immobilisation
	const OTHER = 'other'; // Tout autre compte : exploitant, associé, emprunt, avance reçue

	// La TVA d'un règlement, écrite par l'import, qui retient l'écriture de son argent (getVatSettlement())
	const VAT_SETTLEMENT_WRITTEN = 'written';
	const VAT_SETTLEMENT_FROZEN = 'frozen';

	// Ventilée par taux et par règlement, la TVA d'un règlement peut s'écarter de quelques centimes de celle qui attend
	const VAT_DIFFERENCE_MAX = 0.05;

	const VAT_WAITING_CLASSES = [\account\AccountSetting::VAT_SELL_PENDING_CLASS, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, ...\vat\PendingLib::WAITING_CLASSES];

	/**
	 * Pose `cashflowEntry` sur chaque règlement : les pièces qui enregistrent déjà son opération bancaire
	 * (getByPayments()), ou NULL.
	 */
	public static function fill(\Collection $cPayment): void {

		$entries = self::getByPayments($cPayment);

		foreach($cPayment as $ePayment) {
			$ePayment['cashflowEntry'] = $entries[$ePayment['id']] ?? NULL;
		}

	}

	/**
	 * Le règlement n'a rien à écrire : la pièce tient lieu de la sienne. À l'engagement, la TVA qui attendait
	 * l'encaissement lui reste à écrire (fillState()).
	 */
	public static function isIgnored(\payment\Payment $ePayment): bool {

		$ePayment->expects(['cashflowEntry', 'operations']);

		return ($ePayment['cashflowEntry'] !== NULL and $ePayment['operations'] === []);

	}

	/** Écarté sans rien à vérifier, le règlement est en comptabilité : l'écran ne le montre pas plus qu'un règlement importé. */
	public static function isSettled(\payment\Payment $ePayment): bool {

		$ePayment->expects(['entryCheck']);

		return (self::isIgnored($ePayment) and $ePayment['entryCheck'] === NULL);

	}

	/** Relu sous verrou : une pièce a été rattachée, modifiée, dissociée ou supprimée depuis fill(). */
	public static function isChanged(\payment\Payment $ePayment): bool {

		$ePayment->expects(['cashflowEntry']);

		$entry = self::getByPayments(new \Collection([$ePayment]), lock: TRUE)[$ePayment['id']] ?? NULL;

		return (self::getSignature($entry) !== self::getSignature($ePayment['cashflowEntry']));

	}

	private static function getSignature(?array $entry): array {

		return array_map(
			fn(array $piece) => [$piece['hash'], $piece['counterpart'], $piece['net'], $piece['classes']],
			$entry['pieces'] ?? []
		);

	}

	/**
	 * Décide de chaque règlement dont l'opération bancaire est déjà enregistrée, pour l'écran, la synthèse, l'import et la
	 * clôture. À poser après fill() et FecPaymentLib::generate(), qui ne lui a laissé que ses lignes de TVA.
	 *
	 * - `operations` ne garde ces lignes que si l'import doit les écrire : la TVA attend encore, et aucune pièce ne la
	 *   déclare déjà ;
	 * - `vatWaiting` est la TVA du règlement encore en attente, ou NULL ;
	 * - `vatAdvance` est ce que la structure passe elle-même pour un acompte, que l'import n'écrira pas : le `number` du
	 *   document, vide s'il n'en a pas, et la TVA de chaque taux (`rates`), vide quand il ne se sait pas. NULL sinon ;
	 * - `entryCheck` est la pièce que la structure doit vérifier, ou NULL.
	 */
	public static function fillState(\Collection $cPayment): void {

		$cPaymentEntered = new \Collection();
		$cPaymentVat = new \Collection();

		foreach($cPayment as $ePayment) {

			$ePayment->expects(['cashflowEntry', 'operations', 'accountingHash']);

			$ePayment['vatWaiting'] = NULL;
			$ePayment['vatAdvance'] = NULL;
			$ePayment['entryCheck'] = NULL;

			if($ePayment['cashflowEntry'] === NULL) {
				continue;
			}

			$cPaymentEntered[] = $ePayment;

			// Importé, le règlement a écrit sa TVA
			if($ePayment['accountingHash'] !== NULL) {
				$ePayment['operations'] = [];
			} else if($ePayment['operations'] !== []) {
				$cPaymentVat[] = $ePayment;
			}

		}

		if($cPaymentEntered->empty()) {
			return;
		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		if($cPaymentVat->notEmpty()) {
			self::fillVatWaiting($cPaymentVat, $cFinancialYear);
		}

		foreach($cPaymentEntered as $ePayment) {
			$ePayment['entryCheck'] = self::getCheck($ePayment, $cFinancialYear);
		}

	}

	/**
	 * Les règlements d'un même document se partagent la TVA qu'il a en attente, dans leur ordre, sans celle que la structure
	 * a déjà passée pour chacun (getVatEntered()) : l'import ne la sort pas une seconde fois.
	 */
	private static function fillVatWaiting(\Collection $cPayment, \Collection $cFinancialYear): void {

		$waiting = self::getVatWaiting($cPayment, $cFinancialYear);
		$entered = self::getVatEntered($cPayment, $waiting);

		foreach($cPayment as $ePayment) {

			$flipped = self::getVatFlipped($ePayment);
			$done = $entered[$ePayment['id']] ?? 0.0;
			$left = round(abs($flipped) - $done, 2);

			$key = self::getDocumentKey($ePayment);
			$isWritable = (self::acceptVat($ePayment) and $ePayment['cashflowEntry']['isClosed'] === FALSE);

			if($waiting[$key]['isWaiting'] === FALSE) {

				// Le document entrera avant son règlement, et sa TVA attendra alors. Celui d'un acompte n'entre qu'à son exercice, et la
				// TVA est exigible dès l'encaissement : la structure la passe. Celle d'un remboursement n'est reprise qu'à la date de
				// son avoir, la plus tardive des deux (CGI, art. 272, 1) : rien n'est demandé avant lui
				$isAdvance = FecPaymentLib::isAdvancePayment($ePayment, $cFinancialYear);

				if($isAdvance and $isWritable and $flipped > 0.0 and $left > self::VAT_DIFFERENCE_MAX) {
					$ePayment['vatWaiting'] = $left;
					$ePayment['vatAdvance'] = [
						'number' => (string)first($ePayment['operations'])[FecLib::FEC_COLUMN_DOCUMENT],
						'rates' => self::getRatesLeft($ePayment, $left),
					];
				}

				if($isAdvance or $isWritable === FALSE or $done > 0.0) {
					$ePayment['operations'] = [];
				}

				continue;

			}

			// Des lignes qui ne sortent rien de l'attente n'ont rien à y comparer
			if($flipped === 0.0 and $isWritable) {
				continue;
			}

			// Passée en partie, elle n'est plus écrite : l'import passerait la part entière du règlement
			$amount = ($waiting[$key]['balance'] * $flipped < 0.0) ? min(abs($waiting[$key]['balance']), $left) : 0.0;
			$isWaiting = ($amount > 0.0 and round(abs($flipped) - $amount, 2) <= self::VAT_DIFFERENCE_MAX);

			// La structure a déplacé la TVA à un autre compte d'attente : l'import n'écrit pas depuis ce compte, elle la vérifie
			$moved = $waiting[$key]['moved'] + ($waiting[$key]['isInDocument'] ? 0.0 : $waiting[$key]['movedInDocument']);
			$missing = ($isWaiting === FALSE and $moved * $flipped < 0.0) ? min(abs($moved), $left - $amount) : 0.0;

			if($isWaiting or $amount + $missing > self::VAT_DIFFERENCE_MAX) {
				$ePayment['vatWaiting'] = round($amount + $missing, 2);
				$waiting[$key]['balance'] = round($waiting[$key]['balance'] + (($flipped > 0.0) ? $amount : -$amount), 2);
			}

			if($isWritable === FALSE or $isWaiting === FALSE) {
				$ePayment['operations'] = [];
			}

		}

	}

	/**
	 * La TVA que le règlement sort de l'attente à chaque taux, au débit si elle est positive.
	 *
	 * @return array<string, float>
	 */
	private static function getVatRates(\payment\Payment $ePayment): array {

		$rates = [];

		foreach($ePayment['operations'] as $line) {

			if(\account\AccountLabelLib::isFromClasses($line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], self::VAT_WAITING_CLASSES)) {
				$rate = (string)(float)$line[FecLib::EXTRA_FEC_COLUMN_VAT_RATE];
				$rates[$rate] = round(($rates[$rate] ?? 0.0) + (float)$line[FecLib::FEC_COLUMN_DEBIT] - (float)$line[FecLib::FEC_COLUMN_CREDIT], 2);
			}

		}

		return $rates;

	}

	private static function getVatFlipped(\payment\Payment $ePayment): float {
		return round(array_sum(self::getVatRates($ePayment)), 2);
	}

	/**
	 * Ce que la structure passe à chaque taux, vide quand le taux du reste ne se sait pas : elle en a passé une part, d'une
	 * vente à plusieurs taux.
	 *
	 * @return array<string, float>
	 */
	private static function getRatesLeft(\payment\Payment $ePayment, float $left): array {

		$rates = self::getVatRates($ePayment);
		krsort($rates);

		if(count($rates) === 1) {
			return [array_key_first($rates) => $left];
		}

		return (min($rates) > 0.0 and round(array_sum($rates), 2) === $left) ? $rates : [];

	}

	/**
	 * La part de sa TVA que la structure a déjà passée elle-même, pour chaque règlement. L'écriture saisie sous le numéro d'un
	 * document ne dit pas quel règlement elle concerne : elle est répartie entre ceux dont une pièce enregistre l'argent, ceux
	 * des autres mois compris (shareVatEntered()). Un règlement importé, ou à importer sans pièce, écrit sa propre TVA, et une
	 * pièce qui porte la TVA de la vente ou de l'achat l'a déjà déclarée : ils n'y prennent rien.
	 *
	 * @param array $waiting getVatWaiting()
	 * @return array<int, float>
	 */
	private static function getVatEntered(\Collection $cPayment, array $waiting): array {

		$payments = [];
		$flips = [];

		foreach($cPayment as $ePayment) {

			$key = self::getDocumentKey($ePayment);

			if($waiting[$key]['entered'] !== 0.0) {
				$payments[$key][$ePayment['id']] = $ePayment;
				$flips[$ePayment['id']] = self::getVatFlipped($ePayment);
			}

		}

		if($payments === []) {
			return [];
		}

		$cPaymentOther = new \Collection();

		foreach($payments as $key => $paymentsDocument) {

			$ePaymentFlipped = array_find($paymentsDocument, fn(\payment\Payment $ePayment) => ($ePayment['vatWaitingByPayment'][$ePayment['id']] ?? 0.0) !== 0.0);

			if($ePaymentFlipped === NULL) {
				continue;
			}

			$eDocument = $ePaymentFlipped->getElement();
			$vatByPayment = $ePaymentFlipped['vatWaitingByPayment'];

			foreach($eDocument['cPayment'] as $ePayment) {

				if(isset($paymentsDocument[$ePayment['id']]) or $ePayment['accountingHash'] !== NULL) {
					continue;
				}

				$ePaymentOther = clone $ePayment;
				$ePaymentOther->setElement($eDocument);
				$payments[$key][$ePayment['id']] = $ePaymentOther;
				$cPaymentOther[] = $ePaymentOther;

				$flips[$ePayment['id']] = round($flips[$ePaymentFlipped['id']] * ($vatByPayment[$ePayment['id']] ?? 0.0) / $vatByPayment[$ePaymentFlipped['id']], 2);

			}

		}

		self::fill($cPaymentOther);

		$entered = [];

		foreach($payments as $key => $paymentsDocument) {

			$paymentsDocument = array_filter($paymentsDocument, fn(\payment\Payment $ePayment) => (
				$ePayment['cashflowEntry'] !== NULL and
				$ePayment['cashflowEntry']['isAccrual'] and
				self::isVatInEntry($ePayment) === FALSE
			));

			$entered += self::shareVatEntered($paymentsDocument, $flips, $waiting[$key]['entered'], $waiting[$key]['enteredByDate']);

		}

		return $entered;

	}

	/**
	 * L'écriture va au règlement dont l'opération bancaire est du même jour, puis à ceux d'un exercice clos, puis aux autres :
	 * chaque fois au même mois d'abord, et le reste dans l'ordre où ils ont été reçus. Un jour ne donne pas plus que le net de
	 * son mois, l'écriture passée au mauvais jour ayant pu y être annulée.
	 *
	 * L'import n'écrit pas la TVA d'un règlement dont l'exercice est clos, la structure la passe dans le suivant. Servi
	 * d'abord, un règlement de ce mois-là prendrait cette écriture : sa propre TVA ne serait pas écrite, et l'écran
	 * redemanderait celle déjà passée.
	 *
	 * @param array<int, \payment\Payment> $payments
	 * @param array<int, float> $flips Ce que chaque règlement sort de l'attente
	 * @param float $entered getVatWaiting()
	 * @param array<string, float> $enteredByDate getVatWaiting()
	 * @return array<int, float>
	 */
	private static function shareVatEntered(array $payments, array $flips, float $entered, array $enteredByDate): array {

		$sign = $entered <=> 0.0;
		$left = abs($entered);
		$leftByDate = [];
		$leftByMonth = [];

		foreach($enteredByDate as $date => $amount) {
			$month = substr($date, 0, 7);
			$leftByDate[$date] = $sign * $amount;
			$leftByMonth[$month] = round(($leftByMonth[$month] ?? 0.0) + $sign * $amount, 2);
		}

		ksort($leftByMonth);

		$payments = array_filter($payments, fn(\payment\Payment $ePayment) => $flips[$ePayment['id']] * $sign > 0.0);
		uasort($payments, fn(\payment\Payment $a, \payment\Payment $b) => [$a['cashflowEntry']['date'], $a['id']] <=> [$b['cashflowEntry']['date'], $b['id']]);

		$paymentsClosed = array_filter($payments, fn(\payment\Payment $ePayment) => $ePayment['cashflowEntry']['isClosed']);
		$paymentsOpen = array_diff_key($payments, $paymentsClosed);

		$shares = array_fill_keys(array_keys($payments), 0.0);

		$steps = [
			[$payments, 'day'],
			[$paymentsClosed, 'month'],
			[$paymentsClosed, 'all'],
			[$paymentsOpen, 'month'],
			[$paymentsOpen, 'all'],
		];

		foreach($steps as [$paymentsStep, $step]) {

			foreach($paymentsStep as $id => $ePayment) {

				$date = $ePayment['cashflowEntry']['date'];
				$month = substr($date, 0, 7);

				$available = match($step) {
					'day' => min($leftByDate[$date] ?? 0.0, $leftByMonth[$month] ?? 0.0, $left),
					'month' => min($leftByMonth[$month] ?? 0.0, $left),
					'all' => $left,
				};

				$amount = min(round(abs($flips[$id]) - $shares[$id], 2), $available);

				if($amount <= 0.0) {
					continue;
				}

				$shares[$id] = round($shares[$id] + $amount, 2);
				$left = round($left - $amount, 2);

				if($step === 'day') {
					$leftByDate[$date] = round($leftByDate[$date] - $amount, 2);
				}

				// Pris sans égard au mois, il est retiré du plus ancien
				foreach(($step === 'all') ? array_keys($leftByMonth) : [$month] as $monthTaken) {
					$taken = max(0.0, min($leftByMonth[$monthTaken], $amount));
					$leftByMonth[$monthTaken] = round($leftByMonth[$monthTaken] - $taken, 2);
					$amount = round($amount - $taken, 2);
				}

			}

		}

		return $shares;

	}

	/**
	 * Une pièce déclare elle-même la TVA de la vente ou de l'achat. Celle qui la sort de l'attente compte avec les écritures
	 * saisies sous le numéro du document.
	 */
	private static function isVatInEntry(\payment\Payment $ePayment): bool {

		$classes = array_merge(...array_column($ePayment['cashflowEntry']['pieces'], 'classes'));
		$hasClass = fn(array $expected) => array_any($classes, fn(string $class) => \account\AccountLabelLib::isFromClasses($class, $expected));

		return ($hasClass(self::getVatClasses($ePayment)) and $hasClass(self::VAT_WAITING_CLASSES) === FALSE);

	}

	/** Les comptes de la TVA déclarée, collectée par une vente ou déduite par un achat. */
	private static function getVatClasses(\payment\Payment $ePayment): array {

		return self::isPurchase($ePayment) ?
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \account\AccountSetting::VAT_ASSET_CLASS] :
			[\account\AccountSetting::VAT_SELL_CLASS_PREFIX];

	}

	/**
	 * La TVA du règlement quitte l'attente à sa date quand chaque pièce a mis l'argent au compte du tiers ou des chèques,
	 * sans porter elle-même la TVA de la vente ou de l'achat. La TVA d'une commission est déduite au 44566, et ne dit rien
	 * de celle d'une vente. Quand les pièces n'enregistrent qu'une part de l'opération, ou que les autres règlements l'ont
	 * prise en entier, l'argent du règlement n'y est peut-être pas.
	 */
	private static function acceptVat(\payment\Payment $ePayment): bool {

		if($ePayment['cashflowEntry']['isPartial']) {
			return FALSE;
		}

		$classes = self::getVatClasses($ePayment);

		return array_all($ePayment['cashflowEntry']['pieces'], fn(array $piece) => (
			in_array($piece['counterpart'], [self::THIRD_PARTY, self::CHECK], TRUE) and
			array_any($piece['classes'], fn(string $class) => \account\AccountLabelLib::isFromClasses($class, $classes)) === FALSE
		));

	}

	/** La pièce qui laisse un doute sur la vente ou l'achat, sur le compte du tiers ou sur la TVA, ou NULL. */
	private static function getCheck(\payment\Payment $ePayment, \Collection $cFinancialYear): ?array {

		$entry = $ePayment['cashflowEntry'];

		// Importé avec sa banque avant que la pièce soit rattachée, le règlement a sa vente
		if(in_array($ePayment['accountingHash'], $entry['hashesBank'], TRUE)) {
			return NULL;
		}

		// Les pièces ne disent pas qu'elles enregistrent ce règlement
		if($entry['isPartial']) {
			return $entry['pieces'][0];
		}

		$isDocument = self::hasDocument($ePayment, $cFinancialYear);
		$piece = array_find($entry['pieces'], fn(array $piece) => $isDocument ? self::isSettlementToCheck($ePayment, $piece) : self::isDocumentToCheck($ePayment, $piece));

		if($piece !== NULL) {
			return $piece;
		}

		// De la TVA attend encore, que l'import n'écrira pas
		return ($ePayment['vatWaiting'] !== NULL and $ePayment['operations'] === []) ? $entry['pieces'][0] : NULL;

	}

	/**
	 * Le document est importé à l'engagement, ou peut encore l'être : il porte la vente ou l'achat, que la structure
	 * doublerait en l'enregistrant contre le compte de la pièce. Resté hors d'un exercice clos, il n'y a rien écrit.
	 */
	private static function hasDocument(\payment\Payment $ePayment, \Collection $cFinancialYear): bool {

		if(FecPaymentLib::isAdvancePayment($ePayment, $cFinancialYear)) {
			return TRUE;
		}

		if(FecPaymentLib::isAccrualPayment($ePayment, $cFinancialYear) === FALSE) {
			return FALSE;
		}

		$eDocument = $ePayment->getElement();
		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(FecLib::getDocumentDate($eDocument), $cFinancialYear);

		return ($eDocument['accountingHash'] !== NULL or $eFinancialYear->acceptAdd() or $eFinancialYear->isAccrualEnabled() === FALSE);

	}

	/**
	 * La vente ou l'achat manque peut-être : la pièce est passée au compte d'un tiers qui reste créditeur après elle, un
	 * client, ou débiteur, un fournisseur, ou ne nomme pas son tiers, ou tient à un compte qui n'est ni le tiers ni la
	 * vente. Le compte ne dit pas quelle facture manque : la structure vérifie.
	 */
	private static function isDocumentToCheck(\payment\Payment $ePayment, array $piece): bool {

		return match($piece['counterpart']) {
			self::THIRD_PARTY => ($piece['eThirdParty']->empty() or $piece['balance'] * $piece['net'] > 0.0),
			self::CHECK => ($piece['balance'] * $piece['net'] > 0.0),
			self::RESULT => (array_any(
				$piece['classes'],
				fn(string $class) => \account\AccountLabelLib::isFromClasses($class, self::isPurchase($ePayment) ? [\account\AccountSetting::CHARGE_ACCOUNT_CLASS, \account\AccountSetting::ASSET_GENERAL_CLASS] : [\account\AccountSetting::PRODUCT_ACCOUNT_CLASS])
			) === FALSE),
			self::CASH, self::OTHER => TRUE,
		};

	}

	/** Le document attend son règlement au compte de son tiers : une pièce passée ailleurs l'y laisse ouvert. */
	private static function isSettlementToCheck(\payment\Payment $ePayment, array $piece): bool {

		return match($piece['counterpart']) {
			self::THIRD_PARTY => ($piece['eThirdParty']->empty() or self::isOtherThirdParty($ePayment, $piece['eThirdParty'])),
			self::CHECK => ($piece['balance'] * $piece['net'] > 0.0),
			self::CASH, self::RESULT, self::OTHER => TRUE,
		};

	}

	/**
	 * La pièce est-elle au compte d'un autre tiers que celui du document ? Un client sans tiers a celui que l'import retrouve par
	 * son SIREN ou son nom, sans toujours l'y rattacher. Quand aucun ne le représente, l'import de son document le créera.
	 */
	private static function isOtherThirdParty(\payment\Payment $ePayment, \thirdParty\ThirdParty $eThirdPartyPiece): bool {

		$eThirdParty = self::getThirdParty($ePayment);

		// Sans son contenu, la facture électronique n'a pas d'acheteur : c'est le client de sa facture de vente
		$isWithoutContent = ($ePayment['source'] === \payment\Payment::INVOICING and $ePayment['invoicing']['date'] === NULL);

		if($eThirdParty->empty() and ($ePayment['source'] !== \payment\Payment::INVOICING or $isWithoutContent)) {

			$eCustomer = match($ePayment['source']) {
				\payment\Payment::SALE => $ePayment['sale']->getAccountingCustomer(),
				\payment\Payment::INVOICE => $ePayment['invoice']['customer'],
				\payment\Payment::INVOICING => $ePayment['invoicing']['invoice']->empty() ? new \selling\Customer() : $ePayment['invoicing']['invoice']['customer'],
			};

			// Sans client, rien ne dit que la pièce est celle de la vente
			if($eCustomer->empty()) {
				return TRUE;
			}

			$eThirdParty = $eCustomer['thirdParty']->notEmpty() ? $eCustomer['thirdParty'] : \thirdParty\ThirdPartyLib::getByCustomer($eCustomer);

		}

		return ($eThirdParty->notEmpty() and $eThirdPartyPiece->is($eThirdParty) === FALSE);

	}

	private static function isPurchase(\payment\Payment $ePayment): bool {
		return ($ePayment['source'] === \payment\Payment::INVOICING and $ePayment['invoicing']->isBuyer());
	}

	/**
	 * La TVA encore en attente de chaque document, au débit si elle est positive : celle que sa pièce a mise en attente, ou
	 * que la clôture d'un exercice en trésorerie a constatée (financialYear\Accrual), moins ce que ses règlements en ont
	 * sorti. Une facture entrée pour ses seules ventes non constatées a les deux. Une bascule saisie à la main sous le
	 * numéro du document l'a sortie tout autant. Un document encore à importer (FecLib::acceptAccrualImport()) n'a pas fini
	 * de mettre sa TVA en attente (`isWaiting`), même quand une clôture a constaté l'une de ses ventes.
	 *
	 * Seuls comptent les comptes que le règlement solde (`classes`) : une facture d'acompte inscrit aussi sa TVA au 44587,
	 * en sens contraire, jusqu'à la facture finale. Ce qui attend à un autre compte est rendu à part : `movedInDocument`
	 * dans la pièce du document, où la structure a déplacé sa TVA si aucune ligne n'est plus au compte attendu
	 * (`isInDocument`), et `moved` dans une écriture saisie sous son numéro. `entered` est la part de `balance` qu'une telle
	 * écriture a sortie de l'attente, et `enteredByDate` ce que chaque jour en a sorti, tous comptes d'attente réunis.
	 *
	 * @return array<string, array{isWaiting: bool, balance: float, entered: float, enteredByDate: array<string, float>, classes: array<string>, hash: ?string, isInDocument: bool, movedInDocument: float, moved: float}> Par document (getDocumentKey())
	 */
	private static function getVatWaiting(\Collection $cPayment, \Collection $cFinancialYear): array {

		$accruals = self::getAccruals($cPayment, $cFinancialYear);

		$waiting = [];
		$keysByHash = [];
		$documentsByNumber = [];

		foreach($cPayment as $ePayment) {

			$key = self::getDocumentKey($ePayment);

			if(isset($waiting[$key])) {
				continue;
			}

			$eDocument = $ePayment->getElement();
			$isImported = FecLib::isAccrualImported($eDocument, $cFinancialYear);

			$accrued = $accruals[$key]['vat'] ?? 0.0;

			$waiting[$key] = [
				'isWaiting' => ($isImported or ($accrued !== 0.0 and FecLib::acceptAccrualImport($eDocument, $cFinancialYear) === FALSE)),
				'balance' => $accrued,
				'entered' => 0.0,
				'enteredByDate' => [],
				'classes' => array_filter(self::VAT_WAITING_CLASSES, fn(string $class) => array_any(
					$ePayment['operations'],
					fn(array $line) => \account\AccountLabelLib::isFromClass($line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], $class)
				)),
				'hash' => $isImported ? $eDocument['accountingHash'] : NULL,
				'isInDocument' => FALSE,
				'movedInDocument' => 0.0,
				'moved' => 0.0,
			];

			foreach([$isImported ? $eDocument['accountingHash'] : NULL, ...$eDocument['cPayment']->getColumn('accountingHash')] as $hash) {
				if($hash !== NULL) {
					$keysByHash[$hash] = $key;
				}
			}

			// Une vente facturée ensuite garde l'écriture saisie sous son numéro
			$numbers = [first($ePayment['operations'])[FecLib::FEC_COLUMN_DOCUMENT], ...($ePayment['invoice']->empty() ? [] : $ePayment['invoice']['cSale']->getColumn('document'))];

			foreach(array_filter($numbers) as $number) {
				$documentsByNumber[$number][$key] = self::getThirdParty($ePayment);
			}

		}

		$conditions = [];

		if($keysByHash !== []) {
			$conditions[] = fn() => $this->whereHash('IN', array_map(strval(...), array_keys($keysByHash)));
		}

		if($documentsByNumber !== []) {
			$conditions[] = fn() => $this->whereDocument('IN', array_map(strval(...), array_keys($documentsByNumber)));
		}

		if($conditions === []) {
			return $waiting;
		}

		foreach(new \journal\OperationModel()
			->select(['hash', 'date', 'document', 'thirdParty', 'accountLabel', 'type', 'amount', 'financialYear'])
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition([\account\AccountSetting::VAT_TO_REGULATE_CLASS]))
			->whereIsOpening(FALSE)
			->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->or(...$conditions)
			->getCollection() as $eOperation) {

			// Deux fournisseurs peuvent donner le même numéro à leurs factures
			$key = $keysByHash[$eOperation['hash']] ?? array_find_key(
				$documentsByNumber[$eOperation['document']] ?? [],
				fn(\thirdParty\ThirdParty $eThirdParty) => ($eOperation['thirdParty']->empty() or $eThirdParty->empty() or $eOperation['thirdParty']->is($eThirdParty))
			);

			if($key === NULL) {
				continue;
			}

			// Ce que la clôture a constaté tient déjà compte des écritures de son exercice et des précédents
			if(isset($accruals[$key]) and $cFinancialYear[$eOperation['financialYear']['id']]['endDate'] <= $accruals[$key]['endDate']) {
				continue;
			}

			$isDocument = ($eOperation['hash'] === $waiting[$key]['hash']);
			$isEntered = (isset($keysByHash[$eOperation['hash']]) === FALSE);

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $waiting[$key]['classes'])) {
				$waiting[$key]['balance'] = round($waiting[$key]['balance'] + self::getDebit($eOperation), 2);
				$waiting[$key]['entered'] += $isEntered ? self::getDebit($eOperation) : 0.0;
				$waiting[$key]['isInDocument'] = ($waiting[$key]['isInDocument'] or $isDocument);
			} else {
				$waiting[$key][$isDocument ? 'movedInDocument' : 'moved'] += self::getDebit($eOperation);
			}

			if($isEntered) {
				$waiting[$key]['enteredByDate'][$eOperation['date']] = round(($waiting[$key]['enteredByDate'][$eOperation['date']] ?? 0.0) + self::getDebit($eOperation), 2);
			}

		}

		// Déplacée à un autre compte d'attente, elle n'en est pas sortie
		foreach($waiting as $key => ['entered' => $entered, 'enteredByDate' => $enteredByDate]) {
			$left = round(array_sum($enteredByDate), 2);
			$waiting[$key]['entered'] = ($entered * $left > 0.0) ? round((abs($left) < abs($entered)) ? $left : $entered, 2) : 0.0;
		}

		return $waiting;

	}

	/**
	 * La TVA que la dernière clôture en trésorerie a constatée pour chaque document, au débit pour un achat, et la fin de
	 * son exercice. L'ouverture de l'exercice suivant a extourné les constatations d'avant, comme elle extourne celle d'une
	 * clôture à l'engagement, dont rien n'attend plus.
	 *
	 * La constatation d'une vente vaut pour elle et pour chaque facture qui la cite (FecLib::getAccruedSales()), sauf une
	 * facture d'acompte et son avoir, qui n'en prennent que leur propre TVA.
	 *
	 * @return array<string, array{vat: float, endDate: string}>
	 */
	private static function getAccruals(\Collection $cPayment, \Collection $cFinancialYear): array {

		$ids = [\payment\Payment::INVOICE => [], \payment\Payment::SALE => [], \payment\Payment::INVOICING => []];
		$accruals = [];

		foreach($cPayment as $ePayment) {

			$eDocument = $ePayment->getElement();
			$ccAccrual = ($ePayment['source'] === \payment\Payment::INVOICE) ? FecLib::getAccruedSales($eDocument, $cFinancialYear) : new \Collection();

			if($ccAccrual->empty()) {
				$ids[$ePayment['source']][] = $eDocument['id'];
				continue;
			}

			$accruals[self::getDocumentKey($ePayment)] = [
				'vat' => $eDocument->isDeposit() ? -(float)$eDocument['vat'] : -round($ccAccrual->sum(fn(\Collection $cAccrual) => $cAccrual->sum('vat')), 2),
				'endDate' => $cFinancialYear[$ccAccrual->first()->first()['financialYear']['id']]['endDate'],
			];

		}

		foreach([
			\payment\Payment::INVOICE => \financialYear\AccrualLib::getByInvoice(array_unique($ids[\payment\Payment::INVOICE])),
			\payment\Payment::INVOICING => \financialYear\AccrualLib::getByInvoicing(array_unique($ids[\payment\Payment::INVOICING])),
			\payment\Payment::SALE => \financialYear\AccrualLib::getBySale(array_unique($ids[\payment\Payment::SALE])),
		] as $source => $ccAccrual) {

			foreach($ccAccrual as $id => $cAccrual) {

				$vatByEndDate = [];

				foreach($cAccrual as $eAccrual) {

					$eFinancialYear = $cFinancialYear[$eAccrual['financialYear']['id']];

					if($eFinancialYear->isAccrualEnabled()) {
						continue;
					}

					$vatByEndDate[$eFinancialYear['endDate']] ??= 0.0;
					$vatByEndDate[$eFinancialYear['endDate']] += ($eAccrual['type'] === \financialYear\Accrual::SUPPLIER) ? $eAccrual['vat'] : -$eAccrual['vat'];

				}

				if($vatByEndDate === []) {
					continue;
				}

				$endDate = max(array_keys($vatByEndDate));

				$accruals[$source.' '.$id] = [
					'vat' => round($vatByEndDate[$endDate], 2),
					'endDate' => $endDate,
				];

			}

		}

		return $accruals;

	}

	private static function getDocumentKey(\payment\Payment $ePayment): string {
		return $ePayment['source'].' '.$ePayment->getElement()['id'];
	}

	/** Le tiers que l'import donne aux écritures du règlement, vide pour un client qui n'en a pas encore et pour une vente sans client. */
	private static function getThirdParty(\payment\Payment $ePayment): \thirdParty\ThirdParty {

		return match($ePayment['source']) {
			\payment\Payment::INVOICING => \invoicing\InvoicingUi::getThirdPartyCounterpart($ePayment['invoicing']),
			\payment\Payment::INVOICE => $ePayment['invoice']['customer']['thirdParty'],
			\payment\Payment::SALE => $ePayment['sale']->getAccountingCustomer()->empty() ? new \thirdParty\ThirdParty() : $ePayment['sale']->getAccountingCustomer()['thirdParty'],
		};

	}

	/**
	 * Les opérations bancaires que les pièces liées enregistrent en entier, celles de leurs règlements comprises : il ne
	 * leur reste rien à recevoir.
	 *
	 * @return list<int>
	 */
	public static function getCoveredIds(\Collection $cCashflow): array {

		if($cCashflow->empty()) {
			return [];
		}

		$cOperationCashflow = \journal\OperationCashflow::model()
			->select(['cashflow' => ['id', 'amount'], 'operation' => ['hash', 'accountLabel', 'type', 'amount', 'financialYear']])
			->whereCashflow('IN', $cCashflow)
			->getCollection();

		if($cOperationCashflow->empty()) {
			return [];
		}

		$banks = self::getBanks($cOperationCashflow, \financialYear\FinancialYearLib::getAll(), lock: FALSE);
		$ids = [];

		foreach($cOperationCashflow->getColumnCollection('cashflow') as $eCashflow) {

			$entered = round(array_sum($banks[$eCashflow['id']] ?? []), 2);

			if($entered * $eCashflow['amount'] > 0.0 and abs($entered) >= abs($eCashflow['amount'])) {
				$ids[] = $eCashflow['id'];
			}

		}

		return array_values(array_unique($ids));

	}

	/**
	 * Des écritures que seules celles de la TVA d'un règlement accompagnent (FecPaymentLib::generate()) : elles
	 * enregistrent l'argent du règlement à sa place, et ne peuvent donc pas disparaître avant elles.
	 *
	 * @return ?string VAT_SETTLEMENT_WRITTEN tant que cette TVA peut être supprimée, VAT_SETTLEMENT_FROZEN quand elle est
	 * validée ou déclarée, NULL sans TVA
	 */
	public static function getVatSettlement(\Collection $cOperation, bool $lock = FALSE): ?string {

		if($cOperation->empty()) {
			return NULL;
		}

		$cashflowIds = \journal\OperationCashflow::model()
			->select(['cashflow'])
			->whereOperation('IN', $cOperation->getIds())
			->getColumn('cashflow')
			->getIds();

		if($cashflowIds === []) {
			return NULL;
		}

		$cPayment = \payment\Payment::model()
			->select('id')
			->whereStructure(\structure\Structure::getConnected())
			->whereCashflow('IN', array_unique($cashflowIds))
			->getCollection();

		if($cPayment->empty()) {
			return NULL;
		}

		// L'import verrouille le règlement en premier : l'un attend l'autre
		$hashes = self::lock(new \payment\PaymentModel(), $lock)
			->whereId('IN', $cPayment)
			->whereAccountingHash('!=', NULL)
			->whereAccountingHash('NOT IN', array_unique($cOperation->getColumn('hash')))
			->getColumn('accountingHash');

		if($hashes === []) {
			return NULL;
		}

		$isVatOnly = [];
		$isFrozen = [];

		foreach(self::lock(new \journal\OperationModel(), $lock)
			->select(['id', 'hash', 'accountLabel', 'number', 'validatedAt', 'vatDeclaration', 'isOpening', 'financialYear' => \financialYear\FinancialYearElement::getSelection()])
			->whereHash('IN', array_unique($hashes))
			->getCollection() as $eOperation) {

			$hash = $eOperation['hash'];

			$isVatOnly[$hash] = (($isVatOnly[$hash] ?? TRUE) and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CLASS));
			$isFrozen[$hash] = (($isFrozen[$hash] ?? FALSE) or $eOperation->getWriteRefusal() !== NULL);

		}

		$isFrozenVat = array_intersect_key($isFrozen, array_filter($isVatOnly));

		if($isFrozenVat === []) {
			return NULL;
		}

		return in_array(TRUE, $isFrozenVat, TRUE) ? self::VAT_SETTLEMENT_FROZEN : self::VAT_SETTLEMENT_WRITTEN;

	}

	/**
	 * Pour chaque règlement, les pièces qui enregistrent déjà son opération bancaire. Il n'y est que si l'argent des pièces
	 * rattachées, celles des rapprochements exclues, couvre l'opération en entier, ou la dépasse avec les règlements
	 * rapprochés : une pièce qui enregistre seulement le reste d'une opération rapprochée en partie laisse ses règlements
	 * à importer.
	 *
	 * Un règlement garde son opération quand l'annulation de sa vente ou de sa facture retire son rapprochement
	 * (\bank\ReconciliationLib::deleteByPayment()) : son argent est alors dans le reste de l'opération, et toute pièce qui en
	 * enregistre une part l'écarte. L'import écrirait cette part en écart, au 658 ou au 471, ou au-delà du seuil, à
	 * l'engagement, une seconde fois en banque (\payment\Payment::getAccountingGap()). Quand les autres règlements ont pris toute l'opération, la pièce l'écarte si
	 * elle la couvre en entier.
	 *
	 * Les pièces vont de celle qui enregistre le plus à celle qui enregistre le moins (getPieces()). `date` est celle de
	 * l'opération, `isAccrual` et `isClosed` disent si son exercice est tenu à l'engagement et s'il est clos, `isPartial` que
	 * l'argent du règlement n'y est peut-être pas, ces pièces ne couvrant qu'une part de l'opération ou les autres règlements
	 * l'ayant prise en entier. `hashesBank` réunit les pièces qui l'enregistrent, celles de ses rapprochements comprises.
	 *
	 * @return array<int, array{pieces: list<array>, date: string, isAccrual: bool, isClosed: bool, isPartial: bool, hashesBank: list<string>}> Par règlement
	 */
	private static function getByPayments(\Collection $cPayment, bool $lock = FALSE): array {

		$cPayment->expects(['id', 'source', 'cashflow', 'amountIncludingVat']);

		$cPayment = $cPayment->find(fn(\payment\Payment $ePayment) => $ePayment['cashflow']->notEmpty());
		$cashflowIds = array_values(array_unique($cPayment->getColumnCollection('cashflow')->getIds()));

		if($cashflowIds === []) {
			return [];
		}

		// L'opération se verrouille avant ses liens : un rattachement l'écrit aussi, et l'un attend l'autre
		$cCashflow = self::lock(new \bank\CashflowModel(), $lock)
			->select(['id', 'amount', 'date'])
			->whereId('IN', $cashflowIds)
			->getCollection(NULL, NULL, 'id');

		$cOperationCashflow = self::lock(new \journal\OperationCashflowModel(), $lock)
			->select(['cashflow', 'operation' => ['hash', 'accountLabel', 'type', 'amount', 'financialYear']])
			->whereCashflow('IN', $cashflowIds)
			->getCollection();

		if($cOperationCashflow->empty()) {
			return [];
		}

		$reconciled = [];
		$hashesReconciled = [];
		$paymentIdsReconciled = [];

		foreach(self::lock(new \bank\ReconciliationModel(), $lock)
			->select(['id', 'cashflow', 'payment', 'amount', 'accountingHash'])
			->whereCashflow('IN', $cashflowIds)
			->getCollection() as $eReconciliation) {

			$cashflowId = $eReconciliation['cashflow']['id'];

			$reconciled[$cashflowId] = ($reconciled[$cashflowId] ?? 0.0) + $eReconciliation['amount'];
			$hashesReconciled[$cashflowId][] = $eReconciliation['accountingHash'];

			if($eReconciliation['payment']->notEmpty()) {
				$paymentIdsReconciled[] = $eReconciliation['payment']['id'];
			}

		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$banks = self::getBanks($cOperationCashflow, $cFinancialYear, $lock);
		$tolerance = \structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

		$hashes = [];
		$isPartial = [];

		foreach($cPayment as $ePayment) {

			$cashflowId = $ePayment['cashflow']['id'];

			if($cCashflow->offsetExists($cashflowId) === FALSE) {
				continue;
			}

			$banksEntered = array_diff_key($banks[$cashflowId] ?? [], array_flip(array_filter($hashesReconciled[$cashflowId] ?? [])));
			$entered = round(array_sum($banksEntered), 2);

			$amount = $cCashflow[$cashflowId]['amount'];
			$settled = $reconciled[$cashflowId] ?? 0.0;
			$isTaken = FALSE;

			if(in_array($ePayment['id'], $paymentIdsReconciled, TRUE) === FALSE) {
				$isWhole = self::isEntered($amount, $entered, 0.0, $tolerance);
				$amount = round($amount - $settled, 2);
				$isEntered = ($isWhole or $entered * $amount > 0.0);
				// Un remboursement compris dans une opération reçue y laisse un reste à son signe : son argent y est
				$isTaken = ($amount * $cCashflow[$cashflowId]['amount'] <= 0.0 and $amount * $ePayment['amountIncludingVat'] <= 0.0);
			} else {
				$isEntered = self::isEntered($amount, $entered, $settled, $tolerance);
			}

			if($isEntered === FALSE) {
				continue;
			}

			$banksEntered = array_filter($banksEntered, fn(float $bank) => $bank !== 0.0);
			uksort($banksEntered, fn(string $a, string $b) => [abs($banksEntered[$b]), $a] <=> [abs($banksEntered[$a]), $b]);

			$hashes[$ePayment['id']] = array_keys($banksEntered);
			$isPartial[$ePayment['id']] = ($isTaken or abs($entered) < abs($amount));

		}

		if($hashes === []) {
			return [];
		}

		$pieces = self::getPieces(array_values(array_unique(array_merge(...$hashes))), $cFinancialYear, $lock);

		$entries = [];

		foreach($cPayment as $ePayment) {

			if(isset($hashes[$ePayment['id']]) === FALSE) {
				continue;
			}

			$cashflowId = $ePayment['cashflow']['id'];
			$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($cCashflow[$cashflowId]['date'], $cFinancialYear);

			$entries[$ePayment['id']] = [
				'pieces' => array_map(fn(string $hash) => $pieces[$hash], $hashes[$ePayment['id']]),
				'date' => $cCashflow[$cashflowId]['date'],
				'isAccrual' => ($eFinancialYear->notEmpty() and $eFinancialYear->isAccrualEnabled()),
				'isClosed' => ($eFinancialYear->notEmpty() and $eFinancialYear['status'] !== \financialYear\FinancialYear::OPEN),
				'isPartial' => $isPartial[$ePayment['id']],
				'hashesBank' => array_keys($banks[$cashflowId]),
			];

		}

		return $entries;

	}

	/**
	 * L'argent que chaque pièce enregistre sur l'opération bancaire, au signe de l'opération : ses lignes de banque, ou au
	 * livre des recettes, où l'import n'en écrit pas, l'inverse de ses recettes et de ses dépenses (shareBanks()).
	 *
	 * @return array<int, array<string, float>> Par opération, puis par empreinte de pièce
	 */
	private static function getBanks(\Collection $cOperationCashflow, \Collection $cFinancialYear, bool $lock): array {

		$banks = [];
		$hashesCashReceipts = [];

		foreach($cOperationCashflow as $eOperationCashflow) {

			$eOperation = $eOperationCashflow['operation'];
			$debit = self::getDebit($eOperation);

			$isBank = \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS);
			$isCashReceipts = $cFinancialYear[$eOperation['financialYear']['id']]->isCashReceipts();

			// Au livre des recettes, la ligne de banque qu'un rattachement ajoute annulerait les autres
			if($isBank === $isCashReceipts) {
				continue;
			}

			$bank = $isCashReceipts ? -$debit : $debit;

			$cashflowId = $eOperationCashflow['cashflow']['id'];

			$banks[$cashflowId][$eOperation['hash']] = round(($banks[$cashflowId][$eOperation['hash']] ?? 0.0) + $bank, 2);

			if($isCashReceipts) {
				$hashesCashReceipts[] = $eOperation['hash'];
			}

		}

		return self::shareBanks($banks, array_values(array_unique($hashesCashReceipts)), $lock);

	}

	/**
	 * Au livre des recettes, une pièce rattachée à plusieurs opérations se partage entre elles. Chacune prend sa ligne de
	 * banque, que le rattachement a écrite pour son reste (OperationLib::attachOperationsToCashflow()). Ce que la pièce
	 * enregistre en plus de ces lignes, qui ne dit pas quels règlements elle contient, est réparti selon ceux de chacune.
	 *
	 * @param array<int, array<string, float>> $banks Par opération, le montant entier de chaque pièce
	 * @param list<string> $hashes
	 */
	private static function shareBanks(array $banks, array $hashes, bool $lock): array {

		if($hashes === []) {
			return $banks;
		}

		$lines = [];
		$mOperation = new \journal\OperationModel();

		if($lock) {
			$mOperation->option('for-update');
		}

		foreach($mOperation
			->select(['hash', 'type', 'amount', 'cashflowLinked' => new \Sql('m2.cashflow', 'int')])
			->join(\journal\OperationCashflow::model(), 'm1.id = m2.operation')
			->where('m1.hash', 'IN', $hashes)
			->where('m1.accountLabel', 'LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->getCollection() as $eOperation) {

			$hash = $eOperation['hash'];
			$cashflowId = $eOperation['cashflowLinked'];

			$lines[$hash][$cashflowId] = ($lines[$hash][$cashflowId] ?? 0.0) + self::getDebit($eOperation);

		}

		$lines = array_filter($lines, fn(array $linesPiece) => count($linesPiece) > 1);

		if($lines === []) {
			return $banks;
		}

		$cCashflow = \bank\Cashflow::model()
			->select(['id', 'amount'])
			->whereId('IN', array_unique(array_merge(...array_map(array_keys(...), array_values($lines)))))
			->getCollection(NULL, NULL, 'id');

		foreach($lines as $hash => $linesPiece) {

			$reconciled = [];

			foreach($linesPiece as $cashflowId => $line) {
				$reconciled[$cashflowId] = $cCashflow[$cashflowId]['amount'] - $line;
			}

			$reconciledTotal = round(array_sum($reconciled), 2);

			foreach($linesPiece as $cashflowId => $line) {

				if(isset($banks[$cashflowId][$hash])) {
					$excess = $banks[$cashflowId][$hash] - array_sum($linesPiece);
					$banks[$cashflowId][$hash] = round($line + (($reconciledTotal === 0.0) ? 0.0 : $excess * $reconciled[$cashflowId] / $reconciledTotal), 2);
				}

			}

		}

		return $banks;

	}

	private static function isEntered(float $amount, float $entered, float $reconciled, float $tolerance): bool {

		if($entered * $amount <= 0.0) {
			return FALSE;
		}

		// Un règlement peut dépasser son opération de l'écart que la structure accepte
		return (
			abs($entered) >= abs($amount) or
			round(abs($entered + $reconciled) - abs($amount), 2) > $tolerance
		);

	}

	/**
	 * Chaque pièce, par empreinte. `counterpart`, `account`, `net` et `eThirdParty` viennent de getCounterpart(), `classes`
	 * réunit ses comptes hors banque, sur cinq chiffres, et `balance` est le solde du compte du tiers, ou des chèques à
	 * encaisser, reports compris, au débit s'il est positif.
	 *
	 * @param list<string> $hashes
	 * @return array<string, array{hash: string, date: string, eFinancialYear: \financialYear\FinancialYear, classes: list<string>, counterpart: string, account: string, net: float, eThirdParty: \thirdParty\ThirdParty, balance: ?float}>
	 */
	private static function getPieces(array $hashes, \Collection $cFinancialYear, bool $lock): array {

		$operations = [];

		foreach(self::lock(new \journal\OperationModel(), $lock)
			->select(['id', 'hash', 'date', 'type', 'amount', 'accountLabel', 'thirdParty' => ['id', 'name'], 'financialYear'])
			->whereHash('IN', $hashes)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eOperation) {

			$operations[$eOperation['hash']][] = $eOperation;

		}

		$pieces = [];

		foreach($operations as $hash => $operationsPiece) {

			$pieces[$hash] = [
				'hash' => $hash,
				'date' => $operationsPiece[0]['date'],
				'eFinancialYear' => $cFinancialYear[$operationsPiece[0]['financialYear']['id']],
				'classes' => self::getClasses($operationsPiece),
			] + self::getCounterpart($operationsPiece);

		}

		$balances = self::getBalances($pieces, $cFinancialYear);

		foreach(array_keys($pieces) as $hash) {
			$pieces[$hash]['balance'] = $balances[$hash] ?? NULL;
		}

		return $pieces;

	}

	/** @return list<string> */
	private static function getClasses(array $operations): array {

		$classes = array_map(fn(\journal\Operation $eOperation) => substr($eOperation['accountLabel'], 0, 5), $operations);

		$classes = array_values(array_unique(array_filter($classes, fn(string $class) => \account\AccountLabelLib::isFromClass($class, \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE)));
		sort($classes);

		return $classes;

	}

	/**
	 * Le compte que la pièce solde en face de la banque. Une pièce qui passe par le tiers et porte aussi sa vente laisse
	 * le tiers à zéro : elle se lit à son produit. Une commission peut accompagner tout compte, et n'en fait pas une vente.
	 *
	 * @return array{counterpart: string, account: string, net: float, eThirdParty: \thirdParty\ThirdParty}
	 */
	private static function getCounterpart(array $operations): array {

		foreach([
			self::THIRD_PARTY => \account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES,
			self::CHECK => [\account\AccountSetting::CHECK_TO_COLLECT_CLASS],
			self::CASH => [\account\AccountSetting::CASH_ACCOUNT_CLASS],
		] as $counterpart => $classes) {

			$operationsCounterpart = array_values(array_filter($operations, fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)));
			$net = round(array_sum(array_map(self::getDebit(...), $operationsCounterpart)), 2);

			if($net === 0.0) {
				continue;
			}

			$thirdPartyIds = array_unique(array_map(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']['id'] ?? NULL, $operationsCounterpart));

			return [
				'counterpart' => $counterpart,
				'account' => ($counterpart === self::THIRD_PARTY) ? mb_substr($operationsCounterpart[0]['accountLabel'], 0, 3) : first($classes),
				'net' => $net,
				// Une pièce qui réunit plusieurs tiers n'en désigne aucun
				'eThirdParty' => ($counterpart === self::THIRD_PARTY and count($thirdPartyIds) === 1) ? $operationsCounterpart[0]['thirdParty'] : new \thirdParty\ThirdParty(),
			];

		}

		$classesResult = [\account\AccountSetting::PRODUCT_ACCOUNT_CLASS, \account\AccountSetting::CHARGE_ACCOUNT_CLASS, \account\AccountSetting::ASSET_GENERAL_CLASS];
		$classesKnown = [...$classesResult, \account\AccountSetting::BANK_ACCOUNT_CLASS, \account\AccountSetting::VAT_CLASS, ...\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES];

		$hasResult = array_any($operations, fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classesResult));
		$hasOther = array_any($operations, fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classesKnown) === FALSE);

		return [
			'counterpart' => ($hasResult and $hasOther === FALSE) ? self::RESULT : self::OTHER,
			'account' => '',
			'net' => 0.0,
			'eThirdParty' => new \thirdParty\ThirdParty(),
		];

	}

	/**
	 * Le solde du compte de chaque pièce, lu en deux requêtes au plus pour toutes. Un exercice dont les à-nouveaux ne sont
	 * pas passés ne porte pas le solde des précédents : ils s'y ajoutent.
	 *
	 * @return array<string, float>
	 */
	private static function getBalances(array $pieces, \Collection $cFinancialYear): array {

		$scopes = [];
		$financialYearIds = [];
		$thirdPartyIds = [];
		$hasCheck = FALSE;

		foreach($pieces as $hash => $piece) {

			$isThirdParty = ($piece['counterpart'] === self::THIRD_PARTY and $piece['eThirdParty']->notEmpty());

			if($isThirdParty === FALSE and $piece['counterpart'] !== self::CHECK) {
				continue;
			}

			$scopes[$hash] = [
				'key' => $isThirdParty ? $piece['eThirdParty']['id'].' '.$piece['account'] : self::CHECK,
				'financialYearIds' => self::getFinancialYearsCarried($piece['eFinancialYear'], $cFinancialYear),
			];

			array_push($financialYearIds, ...$scopes[$hash]['financialYearIds']);

			if($isThirdParty) {
				$thirdPartyIds[] = $piece['eThirdParty']['id'];
			} else {
				$hasCheck = TRUE;
			}

		}

		$totals = [];
		$debit = new \Sql('SUM(IF(type = '.\journal\Operation::model()->format(\journal\Operation::DEBIT).', amount, -amount))', 'float');

		if($thirdPartyIds !== []) {

			foreach(new \journal\OperationModel()
				->select(['financialYear', 'thirdParty', 'class' => new \Sql('LEFT(accountLabel, 3)', 'string'), 'debit' => $debit])
				->whereFinancialYear('IN', array_unique($financialYearIds))
				->whereThirdParty('IN', array_unique($thirdPartyIds))
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES))
				->group(['financialYear', 'thirdParty', 'class'])
				->getCollection() as $eOperation) {

				$totals[$eOperation['thirdParty']['id'].' '.$eOperation['class']][$eOperation['financialYear']['id']] = $eOperation['debit'];

			}

		}

		if($hasCheck) {

			foreach(new \journal\OperationModel()
				->select(['financialYear', 'debit' => $debit])
				->whereFinancialYear('IN', array_unique($financialYearIds))
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition([\account\AccountSetting::CHECK_TO_COLLECT_CLASS]))
				->group('financialYear')
				->getCollection() as $eOperation) {

				$totals[self::CHECK][$eOperation['financialYear']['id']] = $eOperation['debit'];

			}

		}

		return array_map(
			fn(array $scope) => round(array_sum(array_intersect_key($totals[$scope['key']] ?? [], array_flip($scope['financialYearIds']))), 2),
			$scopes
		);

	}

	/** L'exercice, et ceux qui le précèdent sans interruption tant que ses à-nouveaux ne reprennent pas leur solde. */
	private static function getFinancialYearsCarried(\financialYear\FinancialYear $eFinancialYear, \Collection $cFinancialYear): array {

		$ids = [$eFinancialYear['id']];

		while($eFinancialYear['hasOpeningBalance'] !== TRUE) {

			$endDate = date('Y-m-d', strtotime($eFinancialYear['startDate'].' - 1 DAY'));
			$eFinancialYear = $cFinancialYear->find(fn(\financialYear\FinancialYear $eFinancialYearPrevious) => $eFinancialYearPrevious['endDate'] === $endDate, limit: 1, default: new \financialYear\FinancialYear());

			if($eFinancialYear->empty()) {
				break;
			}

			$ids[] = $eFinancialYear['id'];

		}

		return $ids;

	}

	private static function getDebit(\journal\Operation $eOperation): float {
		return ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
	}

	private static function lock(\ModuleModel $mModule, bool $lock): \ModuleModel {
		return $lock ? $mModule->option('for-update') : $mModule;
	}

}
?>
