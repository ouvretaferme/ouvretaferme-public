<?php
namespace preaccounting;

/**
 * La pièce propre de la reprise des acomptes d'une finale de vente, quand aucun de ses règlements ne peut la porter
 * (FecLib::isDepositTakeoverPayment()) : la finale est soldée par ses seuls acomptes, ou tous ses règlements sont entrés
 * en comptabilité avant elle, depuis la vente. Hors engagement seulement : à l'engagement, la pièce de la finale porte
 * la reprise (FecInvoiceLib).
 *
 * La pièce est justifiée par la facture finale (PCG, art. 1031-3) : son numéro propre, `<numéro de la finale>-REPRISE`,
 * la retrouve au journal, et son libellé cite la finale, sa date et les acomptes qu'elle reprend. Elle écrit les lignes
 * mêmes que la reprise portée par un règlement (generateDepositTakeover(), generateInvoicingDepositTakeover()) : le
 * 4191 et le 44587 de chaque acompte soldés, le produit aux taux de la finale. Quand plus rien ne reste à régler, la pièce
 * porte aussi la taxe de la finale que ses acomptes et ses règlements n'ont pas portée (getVatLeft()).
 *
 * Sa date (getDates()) :
 * - celle de la finale, dans son exercice ouvert : le produit est rattaché à l'exercice de la livraison (CGI, art. 38,
 *   2 bis). Quand la période de TVA de ce jour est déclarée, la déclaration suivante prend la pièce avec les écritures
 *   datées d'avant elle (\vat\VatLib::getSearchForPeriod()), aux mêmes cases que si elle était datée d'aujourd'hui, et la
 *   taxe de l'acompte, déclarée à son encaissement, reste au 44571. Seule une pièce qui porte de la taxe y est mentionnée
 *   parmi les recettes omises (\vat\VatLib::getCaughtUp()) ;
 * - le premier jour de l'exercice ouvert qui suit, quand l'exercice de la finale est clos : le 4191 et le 44587 y
 *   viennent des à-nouveaux, et l'écriture porte la date de la finale comme survenance (PCG, art. 1031-4). Si ce jour est
 *   dans une période déclarée et que la pièce change une case (changesBoxes()), elle prend la date du jour.
 *
 * Une finale dont la créance entière est reportée d'un exercice clos a une autre pièce, sans produit
 * (FecTakeoverCarriedLib).
 */
class FecTakeoverLib extends FecLib {

	const DOCUMENT_SUFFIX = '-REPRISE';

	public function __construct(
		protected \Collection $cAccount,
		protected bool $forImport = TRUE,
	) {
	}

	/**
	 * Les finales de vente datées de `$from` à `$to` dont la reprise attend sa pièce propre : hors engagement, avec des
	 * acomptes tous importés, aucun règlement qui l'ait écrite ou qui la portera (hasCarrierToImport()), et aucune pièce
	 * propre au journal.
	 *
	 * @param ?\Collection $cDocument Les finales de ces dates, quand l'appelant les a déjà lues (getFinals())
	 * @return \Collection<\selling\Invoice|\invoicing\Invoicing>
	 */
	public static function getMissing(string $from, string $to, ?\Collection $cDocument = NULL): \Collection {

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		return ($cDocument ?? self::getFinals($from, $to))->find(fn($eDocument) => self::isMissing($eDocument, $cFinancialYear));

	}

	/**
	 * Par source de l'écran d'import et par mois de la finale, ce qu'il compte des pièces propres : celles que l'import écrira
	 * (`todo`), dont celles qu'un compte manquant retient (`incomplete`), et celles qui sont au journal (`imported`).
	 *
	 * @return array<string, array<string, array{todo: int, incomplete: int, imported: int}>>
	 */
	public static function countByMonth(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): array {

		$cDocument = self::getFinals($eFinancialYear['startDate'], $eFinancialYear['endDate'])->find(fn($eDocument) => $eDocument['number'] !== NULL);

		if($cDocument->empty()) {
			return [];
		}

		$documentsWritten = \journal\Operation::model()
			->select(['document' => new \Sql('DISTINCT document', 'string')])
			->whereDocument('IN', array_values($cDocument->makeArray(fn($eDocument) => self::getDocument($eDocument))))
			->getColumn('document');

		$counts = [];

		$add = function(\selling\Invoice|\invoicing\Invoicing $eDocument, string $property) use(&$counts): void {
			$source = self::getImportSource($eDocument);
			$month = substr($eDocument['date'], 0, 7);
			$counts[$source][$month] ??= ['todo' => 0, 'incomplete' => 0, 'imported' => 0];
			$counts[$source][$month][$property]++;
		};

		foreach($cDocument as $eDocument) {
			if(in_array(self::getDocument($eDocument), $documentsWritten, TRUE)) {
				$add($eDocument, 'imported');
			}
		}

		if($eFinancialYear->acceptAdd()) {

			foreach(self::getForImport($eStructure, $eFinancialYear['startDate'], $eFinancialYear['endDate'], $cDocument) as $eDocument) {

				$add($eDocument, 'todo');

				if(ImportLib::getIgnoredReason($eDocument) !== NULL) {
					$add($eDocument, 'incomplete');
				}

			}

		}

		return $counts;

	}

	/** La source de l'écran d'import qui liste cette finale, et dont le bouton écrit sa pièce. */
	public static function getImportSource(\selling\Invoice|\invoicing\Invoicing $eDocument): string {
		return ($eDocument instanceof \invoicing\Invoicing and $eDocument->isBuyer()) ? ResumeLib::SOURCE_PURCHASE : 'invoice';
	}

	/**
	 * Les finales de `$from` à `$to` dont l'import écrira la pièce propre, avec ses lignes, dans la forme des autres
	 * opérations de l'écran d'import. Celle qui n'a rien à reprendre, ou qu'aucun exercice ouvert ne peut recevoir, n'y est
	 * pas : le bouton n'écrirait rien.
	 *
	 * L'écran d'import et le refus de la clôture lisent cette liste. La clôture attend aussi les finales que la plateforme n'a
	 * pas encore rendues (getAwaited()).
	 *
	 * @param ?\Collection $cDocumentFinal Voir getMissing()
	 * @return \Collection<\selling\Invoice|\invoicing\Invoicing>
	 */
	public static function getForImport(\structure\Structure $eStructure, string $from, string $to, ?\Collection $cDocumentFinal = NULL): \Collection {

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$cDocument = new \Collection();

		foreach(self::getMissing($from, $to, $cDocumentFinal) as $eDocumentMissing) {

			$piece = self::prepare($eStructure, $eDocumentMissing, $cFinancialYear);

			if($piece === NULL) {
				continue;
			}

			$eDocument = ($eDocumentMissing instanceof \selling\Invoice) ?
				InvoiceLib::getDepositsByIds([$eDocumentMissing['id']])->first() :
				InvoicingLib::getByIds([$eDocumentMissing['id']])->first();

			$eDocument['operations'] = self::sortOperations($piece['items']);
			$eDocument['missing'] = ['reasons' => [], 'cItem' => new \Collection()];
			$eDocument['takeover'] = [
				'amount' => self::getItemsAdvance($piece['items']),
			];

			$cDocument[] = $eDocument;

		}

		return $cDocument;

	}

	/**
	 * Les finales de vente datées de `$from` à `$to` qui ont des acomptes. Une finale envoyée sur la plateforme se règle par
	 * sa facture électronique.
	 *
	 * @return \Collection<\selling\Invoice|\invoicing\Invoicing>
	 */
	private static function getFinals(string $from, string $to): \Collection {

		$cDocument = new \Collection();

		$cInvoice = self::getInvoicesWithDeposits($from, $to);

		$cDocument->mergeCollection($cInvoice->find(fn(\selling\Invoice $eInvoice) => $eInvoice['invoicing']->empty()));
		$cDocument->mergeCollection(self::getInvoicingsWithDeposits($cInvoice, $from, $to));

		return $cDocument;

	}

	/**
	 * Les factures de vente finales datées de `$from` à `$to` qui ont des acomptes, envoyées ou non sur la plateforme.
	 *
	 * @return \Collection<\selling\Invoice>
	 */
	private static function getInvoicesWithDeposits(string $from, string $to): \Collection {

		return \selling\Invoice::model()
			->select(['id', 'number', 'date', 'deposits', 'invoicing'])
			->whereProfile(\selling\Invoice::FINAL)
			->whereStatus(\selling\Invoice::GENERATED)
			->where('JSON_LENGTH(deposits) > 0')
			->whereDate('>=', $from)
			->whereDate('<=', $to)
			->whereStructure(\structure\Structure::getConnected())
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Les finales électroniques de vente qui ont des acomptes : celles dont la liste `deposits` en cite, et celles des
	 * factures de vente données, dont les acomptes sont parfois restés papier (InvoicingLib::getPaperDepositIds()). Une
	 * finale envoyée sur la plateforme se règle par sa facture électronique, qui n'a sa date qu'à son retour : elle n'est pas
	 * lue avant.
	 *
	 * @param \Collection<\selling\Invoice> $cInvoice Les factures de vente qui ont des acomptes
	 * @return \Collection<\invoicing\Invoicing>
	 */
	private static function getInvoicingsWithDeposits(\Collection $cInvoice, ?string $from = NULL, ?string $to = NULL): \Collection {

		$sentIds = $cInvoice->getColumnCollection('invoicing')->getIds();

		return \invoicing\Invoicing::model()
			->select(\invoicing\Invoicing::getSelection())
			->whereProfile(\invoicing\Invoicing::FINAL)
			->or(
				fn() => $this->where('JSON_LENGTH(deposits) > 0'),
				fn() => $this->whereId('IN', $sentIds),
			)
			->whereDate('!=', NULL)
			->whereDate('>=', $from, if: $from !== NULL)
			->whereDate('<=', $to, if: $to !== NULL)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection()
			->find(fn(\invoicing\Invoicing $eInvoicing) => ($eInvoicing->isSeller() and $eInvoicing->isDead() === FALSE));

	}

	/** La finale attend-elle sa pièce propre ? */
	public static function isMissing(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear): bool {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($eDocument['date'], $cFinancialYear);

		// Sans numéro, la pièce n'aurait pas le sien, qui la retrouve au journal
		if($eFinancialYear->empty() or $eDocument['number'] === NULL) {
			return FALSE;
		}

		$cPayment = self::getPayments($eDocument);

		if(self::isAccrual($eFinancialYear)) {

			// À l'engagement, la pièce de la finale porte la reprise, et ne manque que quand elle n'entrera jamais : un
			// règlement passé depuis la vente l'a déjà soldée (FecLib::acceptAccrualDocument())
			$eDocumentExport = ($eDocument instanceof \selling\Invoice) ? InvoiceLib::getDepositsByIds([$eDocument['id']])->first() : InvoicingLib::getByIds([$eDocument['id']])->first();

			if($eDocumentExport['accountingHash'] !== NULL or self::acceptAccrualDocument($eDocumentExport)) {
				return FALSE;
			}

		} else if(self::hasCarrierToImport($eDocument, $cPayment, $eFinancialYear)) {
			return FALSE;
		}

		return self::isUnwritten($eDocument, $cPayment, $eFinancialYear);

	}

	/** Les acomptes de la finale, tous en comptabilité, attendent-ils encore une reprise qu'aucune écriture ne porte ? */
	private static function isUnwritten(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cPayment, \financialYear\FinancialYear $eFinancialYear): bool {

		if(self::getTakeoverWriters($cPayment, $eDocument) !== []) {
			return FALSE;
		}

		// Un acompte qui n'est pas en comptabilité n'a rien écrit au 4191 que la reprise solderait
		if(self::areDepositsImported($eDocument) === FALSE) {
			return FALSE;
		}

		if($eFinancialYear->acceptAdd() and self::isExpectedIn($eDocument, $eFinancialYear) === FALSE) {
			return FALSE;
		}

		return self::hasPiece($eDocument) === FALSE;

	}

	/**
	 * Les finales de `$from` à `$to` parties sur la plateforme et pas encore revenues, dont la reprise des acomptes reste à
	 * écrire. Leur facture électronique n'a ni date ni lignes : la date est celle de leur facture de vente, et l'import ne les
	 * prend qu'à leur retour. Celle que la plateforme a rejetée ne reviendra pas, une autre facture reprend ses acomptes.
	 *
	 * Celle qui n'a rien à reprendre n'y est pas : son acompte et les avoirs qui le rendent en entier se sont soldés au 4191 et
	 * au 44587, ou elle est à 0 € et n'écrira aucune ligne (FecLib::getDepositProductByRate()).
	 *
	 * Un règlement qui portera la reprise ne la dispense pas d'attendre : il n'entre pas avant le retour de sa facture. À
	 * l'engagement, la pièce de la finale déjà écrite avant l'envoi l'a portée.
	 *
	 * @return \Collection<\invoicing\Invoicing> `takeover` dans la forme de getForImport()
	 */
	public static function getAwaited(string $from, string $to): \Collection {

		$sentIds = self::getInvoicesWithDeposits($from, $to)->getColumnCollection('invoicing')->getIds();

		if($sentIds === []) {
			return new \Collection();
		}

		$cInvoicing = \invoicing\Invoicing::model()
			->select(\invoicing\Invoicing::getSelection())
			->whereId('IN', $sentIds)
			->whereDate(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$cDocument = new \Collection();

		foreach($cInvoicing as $eInvoicing) {

			$eInvoicing['date'] = $eInvoicing['invoice']['date'];

			if(
				$eInvoicing->isDead() or
				$eInvoicing['accountingHash'] !== NULL or
				self::isUnwritten($eInvoicing, self::getPayments($eInvoicing), \financialYear\FinancialYearLib::getFinancialYearForDate($eInvoicing['date'], $cFinancialYear)) === FALSE
			) {
				continue;
			}

			['advance' => $advance, 'vat' => $vat] = self::getDepositAdvance($eInvoicing);

			if(($advance === 0.0 and $vat === 0.0) or $eInvoicing['invoice']['priceIncludingVat'] === 0.0) {
				continue;
			}

			$eInvoicing['takeover'] = [
				'amount' => abs($advance),
				'isAwaited' => TRUE,
			];

			$cDocument[] = $eInvoicing;

		}

		return $cDocument;

	}

	/**
	 * Un règlement payé de la finale portera-t-il la reprise à son import (FecLib::isDepositTakeoverPayment()) ? Celui qui
	 * entre dans l'exercice de la finale. Un règlement d'un exercice suivant y laisserait le produit de la vente, et celui que
	 * rien ne rapproche encore n'a pas de date d'entrée : la pièce propre s'écrit alors sans les attendre. Un exercice clos
	 * n'en reçoit plus, et tout règlement à venir la porte.
	 *
	 * Un règlement dont une ligne du cahier peut encore entrer en comptabilité compte comme restant à importer quand ses taux ne
	 * sont plus ceux de la finale (hasOtherRates()) : ses lignes laisseront une taxe que la pièce propre écrit, et elle vient
	 * après elles (getVatLeft()).
	 */
	private static function hasCarrierToImport(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cPayment, \financialYear\FinancialYear $eFinancialYear): bool {

		$paymentsPartly = array_keys(array_filter(self::getPaymentsPartlyImported($cPayment)));

		return $cPayment->contains(fn(\payment\Payment $ePayment) => (
			($ePayment['accountingHash'] === NULL or (in_array($ePayment['id'], $paymentsPartly, TRUE) and self::hasOtherRates($eDocument, $ePayment))) and
			self::isAfterFinancialYear($eDocument, $ePayment, $eFinancialYear) === FALSE and
			($eFinancialYear->acceptAdd() === FALSE or self::isDated($ePayment))
		));

	}

	/** Le règlement a-t-il sa date d'entrée, celle de la banque, de la caisse validée ou de la cagnotte ? */
	private static function isDated(\payment\Payment $ePayment): bool {

		return (
			$ePayment['accountingHash'] !== NULL or
			$ePayment['cashflow']->notEmpty() or
			$ePayment['cashStatus'] === \payment\Payment::VALID or
			$ePayment['methodWallet']->notEmpty()
		);

	}

	/**
	 * Le règlement entre-t-il après l'exercice de la finale, quand cet exercice attend sa reprise (isExpectedIn()) ? Quand il ne
	 * l'attend pas, le règlement la porte.
	 */
	public static function isAfterFinancialYear(\selling\Invoice|\invoicing\Invoicing $eDocument, \payment\Payment $ePayment, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): bool {

		if($eFinancialYear->empty()) {
			$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($eDocument['date'], \financialYear\FinancialYearLib::getAll());
		}

		// Sans numéro, la finale n'aura pas sa pièce propre (isMissing()), et celle d'un achat n'en a pas
		if(
			$eFinancialYear->empty() or
			$eFinancialYear->acceptAdd() === FALSE or
			$eDocument['number'] === NULL or
			($eDocument instanceof \invoicing\Invoicing and $eDocument->isBuyer())
		) {
			return FALSE;
		}

		return (
			self::getPaymentDate($ePayment, $eDocument['date']) > $eFinancialYear['endDate'] and
			self::isExpectedIn($eDocument, $eFinancialYear)
		);

	}

	/**
	 * Les finales d'un exercice ouvert dont un règlement d'un exercice suivant a porté la reprise : le produit de la vente est
	 * entré après elle. La structure supprime les écritures de ce règlement, puis importe la reprise et le règlement, chacun à
	 * sa date.
	 *
	 * @return array{writable: \Collection, frozen: \Collection} `frozen` pour celles dont le règlement ne peut plus être supprimé
	 * (Operation::acceptWrite()) ; `takeoverPayments`, les règlements de chacune qui l'ont portée, avec leur date
	 * (`takeoverDate`) ; `takeoverFinancialYear`, l'exercice de la finale et celui de chaque règlement
	 */
	public static function getCarriedAfter(\financialYear\FinancialYear $eFinancialYear): array {

		$carried = ['writable' => new \Collection(), 'frozen' => new \Collection()];

		if($eFinancialYear->acceptAdd() === FALSE or self::isAccrual($eFinancialYear)) {
			return $carried;
		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		foreach(self::getFinals($eFinancialYear['startDate'], $eFinancialYear['endDate']) as $eDocument) {

			$cPayment = self::getPayments($eDocument)->find(fn(\payment\Payment $ePayment) => (
				$ePayment['accountingHash'] !== NULL and
				self::isAfterFinancialYear($eDocument, $ePayment, $eFinancialYear)
			));

			$writers = self::getTakeoverWriters($cPayment, $eDocument);

			if($writers === []) {
				continue;
			}

			$cPaymentWriter = $cPayment->find(fn(\payment\Payment $ePayment) => in_array($ePayment['id'], $writers, TRUE));
			$cOperation = \journal\Operation::model()
				->select(\journal\Operation::getSelection())
				->whereHash('IN', array_values(array_filter(self::getHashes($cPaymentWriter))))
				->getCollection();

			$eDocument['takeoverFinancialYear'] = $eFinancialYear;

			foreach($cPaymentWriter as $ePayment) {
				$ePayment['takeoverDate'] = self::getPaymentDate($ePayment, $eDocument['date']);
				$ePayment['takeoverFinancialYear'] = \financialYear\FinancialYearLib::getFinancialYearForDate($ePayment['takeoverDate'], $cFinancialYear);
			}

			$eDocument['takeoverPayments'] = $cPaymentWriter;
			$carried[$cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation->acceptWrite() === FALSE) ? 'frozen' : 'writable'][] = $eDocument;

		}

		return $carried;

	}

	/**
	 * Chaque acompte de la finale est-il en comptabilité, par sa pièce à l'engagement ou par tous ses règlements payés ? Celui
	 * que la finale attend (InvoicingLib::getPaperDepositIds()) n'y est pas encore : la reprise ne s'écrit qu'une fois, et ce
	 * qu'il recevrait après elle resterait au 4191.
	 */
	public static function areDepositsImported(\selling\Invoice|\invoicing\Invoicing $eDocument): bool {

		$cDeposit = self::getDeposits($eDocument);

		if($cDeposit->empty() or isset($eDocument['eDepositAwaited'])) {
			return FALSE;
		}

		$cPaymentDeposit = self::getDepositPayments($cDeposit);

		foreach($cDeposit as $eDeposit) {

			if($eDeposit['accountingHash'] !== NULL) {
				continue;
			}

			$cPaymentPaid = self::getPaymentsOfDeposit($cPaymentDeposit, $eDeposit);

			if(
				$cPaymentPaid->empty() or
				$cPaymentPaid->find(fn(\payment\Payment $ePayment) => $ePayment['accountingHash'] === NULL)->notEmpty()
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * L'exercice de la finale attend-il la reprise de ses acomptes ? Pas quand l'un d'eux est entré après lui, ni quand sa
	 * créance validée les compte déjà : la vente y serait deux fois.
	 */
	private static function isExpectedIn(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {
		return (self::areDepositsEntered($eDocument, $eFinancialYear) and FecTakeoverCarriedLib::isValidatedWhole($eDocument, $eFinancialYear) === FALSE);
	}

	/**
	 * Les acomptes de la finale sont-ils tous reçus au plus tard le dernier jour de cet exercice ? La créance du dernier jour
	 * compte encore dans la vente celui qui l'est après, et sa reprise l'y mettrait une seconde fois. La date est celle de son
	 * mouvement bancaire. Celui dont un règlement n'est pas daté n'est pas encore reçu.
	 */
	private static function areDepositsEntered(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {

		$cDeposit = self::getDeposits($eDocument);
		$cPaymentDeposit = self::getDepositPayments($cDeposit);

		foreach($cDeposit as $eDeposit) {

			// À l'engagement, la pièce de l'acompte l'a mis au 4191 à sa date, avant la finale
			if($eDeposit['accountingHash'] !== NULL) {
				continue;
			}

			$cPayment = self::getPaymentsOfDeposit($cPaymentDeposit, $eDeposit);

			// La date de banque, que lit la créance : un règlement clos garde sa pièce en décembre quand l'argent arrive en janvier
			if($cPayment->empty() or $cPayment->contains(fn(\payment\Payment $ePayment) => (
				self::isDated($ePayment) === FALSE or
				self::getPaymentDate($ePayment, $eDocument['date']) > $eFinancialYear['endDate']
			))) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/** Les règlements de cet acompte : celui d'un acompte électronique cite aussi sa facture de vente. */
	private static function getPaymentsOfDeposit(\Collection $cPaymentDeposit, \selling\Invoice|\invoicing\Invoicing $eDeposit): \Collection {

		$property = ($eDeposit instanceof \selling\Invoice) ? 'invoice' : 'invoicing';

		return $cPaymentDeposit->find(fn(\payment\Payment $ePayment) => $ePayment[$property]->is($eDeposit));

	}

	/**
	 * Les factures d'acompte de la finale, avec leur numéro, leur date et l'empreinte de leur pièce : une finale électronique en a
	 * d'électroniques, et d'autres par leur facture de vente (InvoicingLib::getPaperDepositIds()).
	 *
	 * @return \Collection<\selling\Invoice|\invoicing\Invoicing>
	 */
	private static function getDeposits(\selling\Invoice|\invoicing\Invoicing $eDocument): \Collection {

		[$invoiceIds, $invoicingIds] = ($eDocument instanceof \selling\Invoice) ?
			[$eDocument['deposits'], []] :
			[InvoicingLib::getPaperDepositIds(new \Collection([$eDocument]))[$eDocument['id']] ?? [], $eDocument['deposits']];

		$cDeposit = new \Collection();

		foreach([
			[\selling\Invoice::model(), $invoiceIds, []],
			[\invoicing\Invoicing::model(), $invoicingIds, ['invoice' => ['id', 'invoicing']]],
		] as [$mDeposit, $depositIds, $invoiceProperties]) {

			if($depositIds !== []) {
				$cDeposit->mergeCollection($mDeposit
					->select(array_merge(['id', 'number', 'date', 'accountingHash'], $invoiceProperties))
					->whereId('IN', $depositIds)
					->sort(['id' => SORT_ASC])
					->getCollection());
			}

		}

		return InvoicingLib::removeReplacedDeposits($cDeposit);

	}

	/** Les règlements payés de la finale, avec ce qu'en lit getTakeoverWriters(). */
	public static function getPayments(\selling\Invoice|\invoicing\Invoicing $eDocument): \Collection {

		return \payment\Payment::model()
			->select(['id', 'accountingHash', 'amountIncludingVat', 'methodWallet', 'paidAt', 'cashStatus', 'cashflow' => ['date']])
			->whereStructure(\structure\Structure::getConnected())
			->whereStatus(\payment\Payment::PAID)
			->whereSource($eDocument instanceof \selling\Invoice ? \payment\Payment::INVOICE : \payment\Payment::INVOICING)
			->where($eDocument instanceof \selling\Invoice ? 'invoice' : 'invoicing', $eDocument)
			->getCollection(index: 'id');

	}

	/**
	 * Les règlements dont une ligne du cahier est au journal et une autre pas encore : un règlement a une ligne par taux, et la
	 * première importée lui donne déjà son empreinte (ImportLib::importCash()). Une ligne attend quand elle est en brouillon ou
	 * qu'un compte lui manque, et écrira elle-même sa taxe. Une ligne qui n'entrera plus (\cash\CashLib::canEnterAccounting()) a vu
	 * la sienne déclarée ailleurs ou jamais.
	 *
	 * @return array<int, bool> Par règlement, si l'une de ces lignes peut encore entrer en comptabilité
	 */
	private static function getPaymentsPartlyImported(\Collection $cPayment): array {

		$payments = $cPayment->find(fn(\payment\Payment $ePayment) => $ePayment['accountingHash'] !== NULL)->getIds();

		if($payments === []) {
			return [];
		}

		$partly = [];

		foreach(\cash\Cash::model()
			->select(['payment', 'date', 'register' => ['status']])
			->wherePayment('IN', $payments)
			->whereAccountNumber(NULL)
			->whereAccountingHash(NULL)
			->whereStatus('!=', \cash\Cash::DELETED)
			->getCollection() as $eCash) {
			$paymentId = $eCash['payment']['id'];
			$partly[$paymentId] = (($partly[$paymentId] ?? FALSE) or \cash\CashLib::canEnterAccounting($eCash));
		}

		return $partly;

	}

	/** Les lignes du cahier d'un règlement se partagent-elles entre d'autres taux que la finale, qui a changé depuis ? */
	private static function hasOtherRates(\selling\Invoice|\invoicing\Invoicing $eDocument, \payment\Payment $ePayment): bool {

		$eDocumentRates = $eDocument->model()
			->select(array_merge(['priceIncludingVat', 'vatByRate'], ($eDocument instanceof \selling\Invoice) ? ['taxes'] : []))
			->whereId($eDocument)
			->get();

		$price = (float)$eDocumentRates['priceIncludingVat'];

		if($price === 0.0) {
			return FALSE;
		}

		$amounts = [];

		foreach(\cash\Cash::model()
			->select(['type', 'vatRate', 'amountIncludingVat'])
			->wherePayment($ePayment)
			->whereAccountNumber(NULL)
			->whereStatus('!=', \cash\Cash::DELETED)
			->getCollection() as $eCash) {
			$vatRate = (string)(float)$eCash['vatRate'];
			$amounts[$vatRate] = ($amounts[$vatRate] ?? 0.0) + (($eCash['type'] === \cash\Cash::CREDIT) ? 1 : -1) * $eCash['amountIncludingVat'];
		}

		$part = array_sum($amounts) / $price;

		foreach($eDocumentRates['vatByRate'] as ['vatRate' => $vatRate, 'amount' => $amount, 'vat' => $vat]) {
			$vatRate = (string)(float)$vatRate;
			$isIncluding = ($eDocument instanceof \selling\Invoice and $eDocumentRates['taxes'] === \selling\Sale::INCLUDING);
			$amounts[$vatRate] = ($amounts[$vatRate] ?? 0.0) - ($isIncluding ? $amount : $amount + $vat) * $part;
		}

		// Chaque ligne est arrondie au centime
		return array_any($amounts, fn(float $amount) => abs(round($amount, 2)) > 0.02);

	}

	/** Les règlements payés des acomptes de la finale (getDeposits()), que chacun nomme par la colonne de sa facture. */
	private static function getDepositPayments(\Collection $cDeposit): \Collection {

		return \payment\Payment::model()
			->select(['id', 'accountingHash', 'invoice', 'invoicing', 'amountIncludingVat', 'methodWallet', 'paidAt', 'cashStatus', 'cashflow' => ['date']])
			->whereStructure(\structure\Structure::getConnected())
			->whereStatus(\payment\Payment::PAID)
			->or(
				fn() => $this->whereInvoice('IN', $cDeposit->find(fn($eDeposit) => $eDeposit instanceof \selling\Invoice)),
				fn() => $this->whereInvoicing('IN', $cDeposit->find(fn($eDeposit) => $eDeposit instanceof \invoicing\Invoicing)),
			)
			->getCollection(index: 'id');

	}

	public static function getDocument(\selling\Invoice|\invoicing\Invoicing $eDocument): string {
		$eDocument->expects(['number']);

		return $eDocument['number'].self::DOCUMENT_SUFFIX;
	}

	/** La pièce propre de la finale de ces règlements est-elle déjà au journal ? */
	public static function hasPieceForPayments(\Collection $cPayment): bool {

		$documents = self::getDocumentsForPayments(
			\payment\Payment::model()
				->select(['invoice', 'invoicing'])
				->whereId('IN', $cPayment->getIds())
				->getCollection()
		);

		return $documents !== [] and \journal\Operation::model()
			->whereDocument('IN', $documents)
			->exists();

	}

	/**
	 * Ce qui retient les écritures d'une finale à acomptes ou d'un de ses règlements : elles se défont dans l'ordre inverse
	 * de leur import. NULL quand rien ne les retient.
	 *
	 * @param $lock Relu dans la transaction qui défait le groupe : un import validé depuis la première lecture y ajoute une
	 * pièce, et le verrou de la finale fait attendre l'un ou l'autre
	 * @return array{reason: string, documents: list<string>, payments: int}|null Ce qui se supprime d'abord : les pièces de
	 * `documents` pour `payment`, les `payments` règlements de ces factures pour `final`
	 */
	public static function getDeletionRefusal(array $hashes, bool $lock = FALSE): ?array {

		$hashes = array_values(array_filter($hashes));

		if($hashes === []) {
			return NULL;
		}

		$documents = self::getPiecesAfterPayments($hashes, $lock);

		if($documents !== []) {
			return ['reason' => 'payment', 'documents' => $documents, 'payments' => 1];
		}

		['documents' => $documents, 'payments' => $payments] = self::getFinalsBeforePayments($hashes, $lock);

		return ($documents === []) ? NULL : ['reason' => 'final', 'documents' => $documents, 'payments' => $payments];

	}

	/**
	 * Les pièces propres écrites d'après un règlement importé sous l'une des empreintes : celles qui portent la taxe que ce
	 * règlement a laissée (getVatLeft()), qu'il écrirait de nouveau à son réimport, et toutes celles d'un exercice à
	 * l'engagement, où la finale entrerait entière une fois son règlement défait (FecLib::acceptAccrualDocument()). Un
	 * règlement mis au cahier a une empreinte par ligne, et ne garde que la dernière (ImportLib::importCash()).
	 *
	 * @return list<string>
	 */
	private static function getPiecesAfterPayments(array $hashes, bool $lock): array {

		$paymentIds = \cash\Cash::model()
			->select(['payment'])
			->whereAccountingHash('IN', $hashes)
			->wherePayment('!=', NULL)
			->getCollection()
			->getColumnCollection('payment')
			->getIds();

		$documents = self::getDocumentsForPayments(
			\payment\Payment::model()
				->select(['invoice', 'invoicing'])
				->whereStructure(\structure\Structure::getConnected())
				->whereSource('IN', [\payment\Payment::INVOICE, \payment\Payment::INVOICING])
				->or(
					fn() => $this->whereAccountingHash('IN', $hashes),
					fn() => $this->whereId('IN', $paymentIds),
				)
				->getCollection(),
			$lock
		);

		if($documents === []) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select(['document', 'accountLabel', 'financialYear' => \financialYear\FinancialYear::getSelection()])
			->whereDocument('IN', $documents)
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => (
				self::isAccrual($eOperation['financialYear']) or
				\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT)
			));

		return array_values(array_unique($cOperation->getColumn('document')));

	}

	/**
	 * Les finales de vente à acomptes dont la pièce, à l'engagement, est sous l'une des empreintes, et qu'un règlement importé
	 * depuis a soldées au 411. Défaite avant lui, la finale ne reviendrait que par sa pièce propre, qui compterait ce
	 * règlement pour du produit et écrirait de nouveau la taxe qu'il a rendue exigible.
	 *
	 * @return array{documents: list<string>, payments: int} Leurs noms et le nombre de ces règlements
	 */
	private static function getFinalsBeforePayments(array $hashes, bool $lock): array {

		$documents = [];
		$payments = 0;

		foreach([
			\selling\Invoice::model()->select(['id', 'number', 'date', 'accountingHash', 'deposits'])->whereStructure(\structure\Structure::getConnected())->whereProfile(\selling\Invoice::FINAL),
			\invoicing\Invoicing::model()->select(\invoicing\Invoicing::getSelection())->whereProfile(\invoicing\Invoicing::FINAL),
		] as $mDocument) {

			$mDocument->whereAccountingHash('IN', $hashes);

			if($lock) {
				$mDocument->option('for-update');
			}

			foreach($mDocument->getCollection() as $eDocument) {

				if(
					($eDocument instanceof \invoicing\Invoicing and $eDocument->isBuyer()) or
					self::getDeposits($eDocument)->empty()
				) {
					continue;
				}

				$cPayment = self::getPayments($eDocument);
				$hashesPayment = array_values(array_filter(self::getHashes($cPayment)));

				// Hors engagement, la finale garde l'empreinte de son règlement
				if(in_array($eDocument['accountingHash'], $hashesPayment, TRUE)) {
					continue;
				}

				// Un acompte entré avant la finale ne la solde pas : sa pièce le reprend (FecLib::generateAdvanceTakeover())
				$hashesBefore = array_merge($hashes, self::getAdvanceHashes($hashesPayment));

				$cPaymentAfter = $cPayment->find(fn(\payment\Payment $ePayment) => array_diff(array_filter(self::getHashes(new \Collection([$ePayment]))), $hashesBefore) !== []);

				if($cPaymentAfter->notEmpty()) {
					$documents[] = ImportUi::getDocumentName($eDocument);
					$payments += $cPaymentAfter->count();
				}

			}

		}

		return ['documents' => $documents, 'payments' => $payments];

	}

	/**
	 * Les finales de l'exercice dont la reprise y est entrée, sous leur pièce propre ou avec un règlement.
	 *
	 * @return \Collection<\selling\Invoice|\invoicing\Invoicing>
	 */
	public static function getEntered(\financialYear\FinancialYear $eFinancialYear): \Collection {

		return self::getFinals($eFinancialYear['startDate'], $eFinancialYear['endDate'])->find(fn($eDocument) => (
			self::hasPiece($eDocument) or
			self::getTakeoverWriters(self::getPayments($eDocument)->find(
				fn(\payment\Payment $ePayment) => self::getPaymentDate($ePayment, $eDocument['date']) <= $eFinancialYear['endDate']
			), $eDocument) !== []
		));

	}

	/** Le produit que la reprise des acomptes fait entrer : ce qu'ils ont crédité au 4191, leur TVA déduite. */
	public static function getSold(\selling\Invoice|\invoicing\Invoicing $eDocument): float {

		['advance' => $advance, 'vat' => $vat] = self::getDepositAdvance($eDocument);

		return round($advance - $vat, 2);

	}

	/** La date où un règlement entre en comptabilité (FecPaymentLib::getPaymentDate()). */
	private static function getPaymentDate(\payment\Payment $ePayment, string $dateDocument): string {
		return $ePayment['cashflow']->notEmpty() ? $ePayment['cashflow']['date'] : ($ePayment['paidAt'] ?? $dateDocument);
	}

	/** Une finale dont les acomptes ont tout payé : aucun règlement ne viendra porter leur reprise. */
	public static function isSettledByDeposits(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal): bool {
		return (round((float)$eDocumentFinal['netPriceIncludingVat'], 2) === 0.0 and $eDocumentFinal['cPayment']->empty());
	}

	/** Le numéro que porterait la pièce propre des finales de ces règlements. */
	private static function getDocumentsForPayments(\Collection $cPayment, bool $lock = FALSE): array {

		$numbers = [];

		foreach([
			[\selling\Invoice::model(), \selling\Invoice::FINAL, $cPayment->getColumnCollection('invoice')->getIds()],
			[\invoicing\Invoicing::model(), \invoicing\Invoicing::FINAL, $cPayment->getColumnCollection('invoicing')->getIds()],
		] as [$mDocument, $profile, $ids]) {

			if($ids === []) {
				continue;
			}

			$mDocument
				->whereId('IN', $ids)
				->whereProfile($profile);

			if($lock) {
				$mDocument->option('for-update');
			}

			$numbers = array_merge($numbers, $mDocument->getColumn('number'));

		}

		return array_values(array_map(fn(string $number) => $number.self::DOCUMENT_SUFFIX, array_filter($numbers)));

	}

	/** La pièce propre de la finale est-elle déjà au journal ? */
	public static function hasPiece(\selling\Invoice|\invoicing\Invoicing $eDocument): bool {

		return \journal\Operation::model()
			->whereDocument(self::getDocument($eDocument))
			->exists();

	}

	/**
	 * Une finale ne s'annule pas tant que sa pièce propre est au journal : la facture qui la remplace reprendrait les mêmes
	 * acomptes une seconde fois. À l'engagement, et quand un règlement a porté la reprise, l'empreinte de la facture ou du
	 * règlement la retient déjà.
	 */
	public static function checkCancel(\selling\Invoice $eInvoice): bool {

		$eInvoice->expects(['structure', 'profile', 'number']);

		if(
			$eInvoice['profile'] !== \selling\Invoice::FINAL or
			$eInvoice['number'] === NULL or
			$eInvoice['structure']->hasAccounting() === FALSE
		) {
			return TRUE;
		}

		\structure\StructureLib::connectDatabase($eInvoice['structure'], FALSE);

		if(self::hasPieceForUpdate($eInvoice)) {
			\selling\Invoice::fail('status.takeover', [self::getDocument($eInvoice)]);
			return FALSE;
		}

		return TRUE;

	}

	/** hasPiece() sous verrou, dans la transaction qui écrit la pièce : l'instantané ne voit pas celle d'un autre import. */
	public static function hasPieceForUpdate(\selling\Invoice|\invoicing\Invoicing $eDocument): bool {

		return \journal\Operation::model()
			->select('id')
			->whereDocument(self::getDocument($eDocument))
			->option('for-update')
			->getCollection()
			->notEmpty();

	}

	/**
	 * Les lignes de la pièce propre, datées de `$date` : celles de la reprise portée par un règlement, sous le numéro et
	 * le libellé de la pièce, et la taxe que plus rien ne portera (getVatLeft()).
	 *
	 * @param bool $withVatLeft FALSE pour comparer deux reprises (generateExcess()), dont les règlements portent la taxe
	 */
	public function generate(\selling\Invoice|\invoicing\Invoicing $eDocument, string $date, string $description, bool $withVatLeft = TRUE): array {

		$cFinancialYear = $this->getFinancialYears();
		$isCashReceipts = \financialYear\FinancialYearLib::getFinancialYearForDate($date, $cFinancialYear)->isCashReceipts();
		$document = self::getDocument($eDocument);

		if($eDocument instanceof \selling\Invoice) {

			$eInvoiceFinal = InvoiceLib::getDepositsByIds([$eDocument['id']])->first();

			$cItem = new \Collection();

			foreach($eInvoiceFinal['cSale'] as $eSale) {
				$cItem->mergeCollection($eSale['cItem']);
			}

			$eInvoiceFinal['cItem'] = $cItem;

			$eDocumentFinal = $eInvoiceFinal;
			$cDeposit = InvoiceLib::getDepositsByIds($eDocument['deposits']);
			$items = $this->generateDepositTakeover($cDeposit, $eInvoiceFinal, $date, $document, $eInvoiceFinal, isCashReceipts: $isCashReceipts);

		} else {

			$eInvoicingFinal = InvoicingLib::getByIds([$eDocument['id']])->first();
			InvoicingLib::attachItemsToLines(new \Collection([$eInvoicingFinal]));

			$eDocumentFinal = $eInvoicingFinal;
			$cDeposit = InvoicingLib::getDeposits($eInvoicingFinal);
			$items = $this->generateInvoicingDepositTakeover($cDeposit, $date, $document, $eInvoicingFinal, $eInvoicingFinal['id'], isPurchase: FALSE, isCashReceipts: $isCashReceipts);

		}

		if($withVatLeft) {
			$items = self::addVatLeft($this->cAccount, $eDocumentFinal, $cDeposit, $items, $date, $document);
		}

		foreach($items as $key => $item) {
			$items[$key][self::FEC_COLUMN_DESCRIPTION] = $description;
			$items[$key][self::FEC_COLUMN_DOCUMENT] = $document;
		}

		return $items;

	}

	/**
	 * La taxe de la finale, par taux, que ni ses acomptes ni ses règlements n'ont portée, quand plus aucun ne viendra :
	 * la finale a changé de taux après un acompte qui la solde, ou après des règlements importés depuis la vente. Elle est due
	 * du seul fait de sa facturation (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9, et CIBS,
	 * art. L215-11). Tant qu'un reste est dû, ou réglé et pas encore importé, son règlement la porte entière
	 * (RatioTransactionLib::splitByVat()).
	 *
	 * Comme à la finale, la taxe d'un taux qu'elle ne porte pas ne se retire d'aucun autre.
	 *
	 * @param \Collection<\selling\Invoice|\invoicing\Invoicing> $cDeposit
	 * @param array $items La reprise des acomptes
	 * @return array<string, float> négative au taux où trop de taxe a été portée ; vide quand les acomptes gardent la leur
	 * (FecLib::isDepositVatKept())
	 */
	private static function getVatLeft(\selling\Invoice|\invoicing\Invoicing $eDocumentFinal, \Collection $cDeposit, array $items): array {

		$cPayment = self::getPayments($eDocumentFinal);
		$paymentsPartly = self::getPaymentsPartlyImported($cPayment);
		$cPayment = $cPayment->find(fn(\payment\Payment $ePayment) => ($ePayment['accountingHash'] !== NULL and isset($paymentsPartly[$ePayment['id']]) === FALSE));
		$net = round((float)$eDocumentFinal['netPriceIncludingVat'], 2);

		// Une finale plus basse que ses acomptes : la structure doit la différence à son client, et le remboursement porte la
		// taxe à rendre
		if($items === [] or $net < 0.0 or round($net - (float)$cPayment->sum('amountIncludingVat'), 2) > 0.0) {
			return [];
		}

		$itemsDeposit = self::getDepositItemsForRatio($items, $cDeposit);

		if(self::isDepositVatKept($eDocumentFinal, $itemsDeposit)) {
			return [];
		}

		// La finale déduit tous ses acomptes. La part qui n'est pas payée, ou dont la facture ne
		// donne pas la taxe par taux, déclare sa taxe avec sa propre écriture : l'ajouter à celle-ci la déclarerait deux fois
		$left = (float)$eDocumentFinal['priceIncludingVat'] - $net;

		foreach($cDeposit->find(fn($eDeposit) => $eDeposit['vatByRate'] !== NULL) as $eDeposit) {
			$left -= (float)(($eDeposit['accountingHash'] !== NULL) ? $eDeposit['netPriceIncludingVat'] : $eDeposit['cPayment']->sum('amountIncludingVat'));
		}

		if(round($left, 2) > 0.0) {
			return [];
		}

		$vatByRate = [];

		foreach($eDocumentFinal['vatByRate'] as ['vatRate' => $vatRate, 'vat' => $vat]) {
			if((float)$vat !== 0.0) {
				$vatByRate[(string)(float)$vatRate] = (float)$vat;
			}
		}

		$vatWritten = self::getVatOfPayments($cPayment);

		if($vatWritten === NULL) {
			return [];
		}

		foreach($itemsDeposit as $item) {

			if(\account\AccountLabelLib::isFromClass($item[self::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS)) {
				// Négatif : la reprise crédite le 44587 que l'acompte a débité
				$vatRate = (string)(float)$item[self::EXTRA_FEC_COLUMN_VAT_RATE];
				$vatWritten[$vatRate] = ($vatWritten[$vatRate] ?? 0.0) - $item[self::FEC_COLUMN_DEVISE_AMOUNT];
			}

		}

		// Un taux que la finale n'a plus vient le premier : sa taxe revient à tous les produits de la pièce, au prorata de leur
		// TTC, avant qu'ils portent celle de la finale
		$vatLeft = array_map(fn(float $vat) => -$vat, array_diff_key($vatWritten, $vatByRate));

		foreach($vatByRate as $vatRate => $vat) {
			$vatLeft[$vatRate] = round($vat - ($vatWritten[$vatRate] ?? 0.0), 2);
		}

		return (round(array_sum($vatLeft), 2) < 0.0) ? [] : array_filter($vatLeft, fn(float $vat) => $vat !== 0.0);

	}

	/**
	 * La taxe collectée que les règlements importés d'une finale ont écrite, par taux. NULL quand une pièce réunit aussi des
	 * règlements d'autres documents : elle ne dit pas la part de chacun.
	 *
	 * @return array<string, float>|null
	 */
	private static function getVatOfPayments(\Collection $cPayment): ?array {

		$hashes = array_values(array_filter(self::getHashes($cPayment)));

		if($hashes === []) {
			return [];
		}

		$isShared = \payment\Payment::model()
			->whereStructure(\structure\Structure::getConnected())
			->whereAccountingHash('IN', $hashes)
			->whereId('NOT IN', $cPayment->getIds())
			->exists();

		if($isShared) {
			return NULL;
		}

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount', 'operation' => ['vatRate']])
			->whereHash('IN', $hashes)
			->whereOperation('!=', NULL)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->getCollection();

		$vatByRate = [];

		foreach($cOperation as $eOperation) {
			$vatRate = (string)(float)$eOperation['operation']['vatRate'];
			$vatByRate[$vatRate] = round(($vatByRate[$vatRate] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);
		}

		return $vatByRate;

	}

	/**
	 * La reprise des acomptes d'une finale de vente, avec la taxe que plus rien ne portera (getVatLeft()) : celle de chaque
	 * taux au 44571, retirée du produit de ce taux au prorata de ses comptes. La ligne de taxe se rattache à un produit de son
	 * taux, où la déclaration lit ce taux (\vat\VatLib::getForCheck()) ; quand la finale n'a plus ce taux, à l'acompte qui l'avait.
	 *
	 * À l'engagement, la pièce d'une finale soldée par ses acomptes n'a pas d'autre ligne que la reprise : elle passe aussi
	 * par ici (FecInvoiceLib, FecInvoicingLib).
	 *
	 * @param \Collection<\selling\Invoice|\invoicing\Invoicing> $cDeposit
	 * @param array $items La reprise des acomptes, dont aucune ligne n'est numérotée
	 */
	public static function addVatLeft(\Collection $cAccount, \selling\Invoice|\invoicing\Invoicing $eDocumentFinal, \Collection $cDeposit, array $items, string $date, string $document): array {

		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL);
		$number = 0;

		foreach(self::getVatLeft($eDocumentFinal, $cDeposit, $items) as $vatRate => $vat) {

			$isRateDropped = (in_array((float)$vatRate, array_map(floatval(...), array_column($eDocumentFinal['vatByRate'], 'vatRate')), TRUE) === FALSE);
			// La ligne de taxe d'un taux déjà traité n'est pas un produit
			$products = array_filter($items, fn(array $item) => (
				($isRateDropped or (string)(float)$item[self::EXTRA_FEC_COLUMN_VAT_RATE] === (string)$vatRate) and
				\account\AccountLabelLib::isFromClasses($item[self::FEC_COLUMN_ACCOUNT_LABEL], [\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS, \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT]) === FALSE
			));

			$total = round(array_sum(array_column($products, self::FEC_COLUMN_DEVISE_AMOUNT)), 2);

			if($total === 0.0) {
				continue;
			}

			$left = $vat;
			$lastKey = array_key_last($products);

			foreach($products as $key => $product) {

				$share = ($key === $lastKey) ? $left : round($vat * $product[self::FEC_COLUMN_DEVISE_AMOUNT] / $total, 2);
				$left = round($left - $share, 2);
				$amount = round($product[self::FEC_COLUMN_DEVISE_AMOUNT] - $share, 2);

				$items[$key][self::FEC_COLUMN_DEVISE_AMOUNT] = $amount;
				$items[$key][self::FEC_COLUMN_CREDIT] = max($amount, 0.0);
				$items[$key][self::FEC_COLUMN_DEBIT] = max(-$amount, 0.0);

			}

			// Sans produit au taux disparu, sa taxe suit le 4191 qui le portait, comme dans la pièce de l'acompte ; sans 4191 à ce
			// taux non plus, elle le garde seule (ImportLib::getUnlinkedVatRate())
			$keyOrigin = $isRateDropped ? array_key_last(array_filter($items, fn(array $item) => (
				(string)(float)$item[self::EXTRA_FEC_COLUMN_VAT_RATE] === (string)$vatRate and
				\account\AccountLabelLib::isFromClass($item[self::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)
			))) : $lastKey;

			$origin = $items[$keyOrigin ?? $lastKey];

			if($keyOrigin !== NULL) {
				$items[$keyOrigin][self::FEC_COLUMN_NUMBER] = ++$number;
			}

			$item = self::getFecLine(
				eAccount    : $cAccount[\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT],
				date        : $date,
				eCode       : $eJournalCode,
				ecritureLib : $document,
				document    : $document,
				documentDate: $date,
				paymentDate : $date,
				amount      : $vat,
				type        : ($vat > 0.0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT,
				payment     : $origin[self::FEC_COLUMN_PAYMENT_METHOD],
				compAuxNum  : '',
				compAuxLib  : '',
				isSummed    : FALSE,
				origin      : $origin[self::EXTRA_FEC_COLUMN_ORIGIN],
				sortDate    : $date,
				elementId   : $origin[self::EXTRA_FEC_COLUMN_ELEMENT_ID],
				vatRate     : (float)$vatRate,
			);

			if($keyOrigin !== NULL) {
				$numberOrigin = $number;
				$item[self::FEC_COLUMN_NUMBER] = ++$number.'-'.$numberOrigin;
			}

			$items[] = $item;

		}

		return $items;

	}

	/**
	 * La contre-passation de ce qu'une finale électronique a repris en trop : sa reprise d'avant, qui reprenait aussi
	 * l'acompte réglé au cahier sur la vente, moins sa reprise d'aujourd'hui, au crédit pour ce qu'elle débitait, au débit
	 * pour ce qu'elle créditait, compte par compte et taux par taux. L'écriture fausse reste au journal, la correction
	 * la solde.
	 */
	public function generateExcess(\invoicing\Invoicing $eDocument, string $date, string $description): array {

		$this->withPaymentsSoldInRegister = TRUE;
		$itemsBefore = $this->generate($eDocument, $date, $description, withVatLeft: FALSE);

		$this->withPaymentsSoldInRegister = FALSE;
		$itemsNow = $this->generate($eDocument, $date, $description, withVatLeft: FALSE);

		$balances = [];
		$templates = [];

		foreach([[$itemsBefore, 1], [$itemsNow, -1]] as [$items, $sign]) {

			foreach($items as $item) {

				$key = $item[self::FEC_COLUMN_ACCOUNT_LABEL].'|'.(string)(float)$item[self::EXTRA_FEC_COLUMN_VAT_RATE];

				$balances[$key] = round(($balances[$key] ?? 0.0) + $sign * ((float)$item[self::FEC_COLUMN_CREDIT] - (float)$item[self::FEC_COLUMN_DEBIT]), 2);
				$templates[$key] ??= $item;

			}

		}

		$items = [];

		foreach($balances as $key => $balance) {

			if($balance === 0.0) {
				continue;
			}

			// La reprise d'avant créditait ce solde de plus : la correction le débite, et l'inverse
			$item = $templates[$key];
			$item[self::FEC_COLUMN_DEBIT] = ($balance > 0.0) ? $balance : 0.0;
			$item[self::FEC_COLUMN_CREDIT] = ($balance < 0.0) ? -$balance : 0.0;
			$item[self::FEC_COLUMN_DEVISE_AMOUNT] = ((float)$templates[$key][self::FEC_COLUMN_DEVISE_AMOUNT] < 0.0 ? 1 : -1) * abs($balance);

			$items[] = $item;

		}

		return $items;

	}

	/**
	 * Le libellé de la pièce : la finale, sa date et les acomptes qu'elle reprend (PCG, art. 1031-3), dans la colonne
	 * description de l'écriture, qui tient 255 caractères.
	 */
	public static function getDescription(\selling\Invoice|\invoicing\Invoicing $eDocument, bool $isExcess = FALSE): string {

		$numbers = self::getDeposits($eDocument)->getColumn('number');

		return mb_substr(ImportUi::getDepositTakeoverDescription($eDocument['number'], $eDocument['date'], array_values(array_filter($numbers)), $isExcess), 0, 255);

	}

	/**
	 * La date de la pièce et sa survenance (voir la classe).
	 *
	 * @return array{string, string}|null `[date, survenance]`, NULL sans exercice ouvert où l'écrire
	 */
	public static function getDates(\selling\Invoice|\invoicing\Invoicing $eDocument, array $items, \Collection $cFinancialYear): ?array {

		$date = $eDocument['date'];
		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, $cFinancialYear);

		if($eFinancialYear->empty()) {
			return NULL;
		}

		if($eFinancialYear->acceptAdd() === FALSE) {

			$eFinancialYearOpen = $cFinancialYear
				->find(fn(\financialYear\FinancialYear $e) => $e->acceptAdd() and $e['startDate'] > $date)
				->sort(['startDate' => SORT_ASC])
				->first();

			if($eFinancialYearOpen === NULL) {
				return NULL;
			}

			// Le premier jour de l'exercice ouvert peut tomber lui aussi dans une période déclarée
			if(self::isDeclared($eFinancialYearOpen['startDate']) and self::changesBoxes($items)) {

				$today = \Clock::date();
				$eFinancialYearToday = \financialYear\FinancialYearLib::getFinancialYearForDate($today, $cFinancialYear);

				return ($eFinancialYearToday->notEmpty() and $eFinancialYearToday->acceptAdd()) ? [$today, $date] : NULL;

			}

			return [$eFinancialYearOpen['startDate'], $date];

		}

		return [$date, $date];

	}

	/** La période de TVA du jour est-elle déclarée ? */
	public static function isDeclared(string $date): bool {

		return \vat\Declaration::model()
			->whereFrom('<=', $date)
			->whereTo('>=', $date)
			->whereStatus('!=', \vat\Declaration::DRAFT)
			->exists();

	}

	/**
	 * La pièce change-t-elle une case de la déclaration ? À chaque taux, la base que le 4191 sort, son montant moins la taxe
	 * que le 44587 rend, est-elle celle que le produit fait entrer ? La taxe qu'elle porte au 44571 suit toujours une base
	 * qui change (getVatLeft()).
	 */
	public static function changesBoxes(array $items): bool {

		$bases = [];

		foreach($items as $item) {

			$vatRate = (string)(float)$item[self::EXTRA_FEC_COLUMN_VAT_RATE];
			$amount = round((float)$item[self::FEC_COLUMN_CREDIT] - (float)$item[self::FEC_COLUMN_DEBIT], 2);
			$accountLabel = $item[self::FEC_COLUMN_ACCOUNT_LABEL];

			if(
				\account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS) or
				\account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS) or
				\account\AccountLabelLib::isFromClass($accountLabel, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)
			) {
				$bases[$vatRate] = round(($bases[$vatRate] ?? 0.0) + $amount, 2);
			}

		}

		return array_any($bases, fn(float $base) => $base !== 0.0);

	}

	/**
	 * Les finales de vente de la structure connectée dont la reprise d'acomptes n'est pas soldée au journal : ce que
	 * leurs acomptes ont crédité au 4191 et débité au 44587, moins ce que leurs reprises ont débité et crédité, sous
	 * l'empreinte de la finale à l'engagement, de ses règlements, de leurs lignes de caisse et de sa pièce propre. Une
	 * finale dont un règlement payé attend encore l'import hors engagement n'y figure pas : il portera la reprise.
	 *
	 * Le mécanisme : `porteur importé` quand la finale a des règlements, tous importés sans reprise ; `sans règlement`
	 * quand elle n'en a aucun, la résiliation d'un abonnement comprise ; `reprise en trop` quand la reprise a débité le
	 * 4191 de plus que les acomptes ne l'ont crédité, comme le faisait une finale électronique dont l'acompte est tenu
	 * au cahier sur la vente.
	 *
	 * @return list<array{type: string, id: int, mechanism: string, advance: float, vat: float, date: string, declared: bool, closed: bool, keeping: string}>
	 */
	public static function getReport(): array {

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$report = [];

		$cInvoice = \selling\Invoice::model()
			->select(['id', 'number', 'date', 'deposits', 'accountingHash', 'invoicing'])
			->whereStructure(\structure\Structure::getConnected())
			->whereProfile(\selling\Invoice::FINAL)
			->whereStatus(\selling\Invoice::GENERATED)
			->where('JSON_LENGTH(deposits) > 0')
			->getCollection();

		$cDocument = new \Collection();
		$cDocument->mergeCollection($cInvoice->find(fn(\selling\Invoice $eInvoice) => $eInvoice['invoicing']->empty()));
		$cDocument->mergeCollection(self::getInvoicingsWithDeposits($cInvoice));

		foreach($cDocument as $eDocument) {

			$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($eDocument['date'], $cFinancialYear);
			$cPayment = self::getPayments($eDocument);

			if(
				$eFinancialYear->notEmpty() and
				self::isAccrual($eFinancialYear) === FALSE and
				self::hasCarrierToImport($eDocument, $cPayment, $eFinancialYear)
			) {
				continue;
			}

			$isInvoice = ($eDocument instanceof \selling\Invoice);

			$hashesTakeover = array_merge([$eDocument['accountingHash']], self::getHashes($cPayment));

			['advance' => $advanceIn, 'vat' => $vatIn] = self::getDepositAdvance($eDocument);
			[$advanceOut, $vatOut] = self::getAdvanceBalance(array_values(array_filter($hashesTakeover)), [self::getDocument($eDocument)]);

			// Un règlement par la cagnotte débite son compte de son montant, qui peut être un 4191 (getTakeoverWriters()),
			// celui d'un acompte comme celui de la finale : ce débit n'est ni une avance ni une reprise
			$advanceOut = round($advanceOut + self::getWalletAdvance($cPayment), 2);

			// Les soldes s'ajoutent : la reprise débite le 4191 que l'acompte a crédité, et crédite le 44587 qu'il a débité
			$advance = round($advanceIn + $advanceOut, 2);
			$vat = round($vatIn + $vatOut, 2);

			if($advance === 0.0 and ($vat === 0.0 or FecTakeoverCarriedLib::isVatAccrued($eDocument, $cFinancialYear))) {
				continue;
			}

			$report[] = [
				'type' => $isInvoice ? 'invoice' : 'invoicing',
				'id' => $eDocument['id'],
				'mechanism' => ($advance < 0.0) ? 'reprise en trop' : ($cPayment->empty() ? 'sans règlement' : 'porteur importé'),
				'advance' => $advance,
				'vat' => $vat,
				'date' => $eDocument['date'],
				'declared' => self::isDeclared($eDocument['date']),
				'closed' => ($eFinancialYear->notEmpty() and $eFinancialYear->acceptAdd() === FALSE),
				'keeping' => $eFinancialYear->empty() ? 'hors exercice' : ($eFinancialYear->isCashReceipts() ? 'livre des recettes' : (self::isAccrual($eFinancialYear) ? 'engagement' : 'trésorerie')),
			];

		}

		return $report;

	}

	/**
	 * Ce que les acomptes de la finale ont crédité au 4191 et débité au 44587, lu au journal sous leurs empreintes, et ces
	 * empreintes.
	 *
	 * @return array{advance: float, vat: float, hashes: list<string>}
	 */
	public static function getDepositAdvance(\selling\Invoice|\invoicing\Invoicing $eDocument): array {

		$cDeposit = self::getDeposits($eDocument);
		$cPaymentDeposit = self::getDepositPayments($cDeposit);

		$hashes = array_values(array_filter(array_merge($cDeposit->getColumn('accountingHash'), self::getHashes($cPaymentDeposit))));

		[$advance, $vat] = self::getAdvanceBalance($hashes, []);

		return [
			'advance' => round($advance + self::getWalletAdvance($cPaymentDeposit), 2),
			'vat' => $vat,
			'hashes' => $hashes,
		];

	}

	/**
	 * Ce que la reprise de la finale crédite au 4191 quand ses acomptes y laissent un débit, 0,00 sinon. Le montant se lit sur
	 * les règlements des acomptes et de leurs avoirs, sauf ceux que le cahier tient sur la vente (getPaymentsSoldInRegister()),
	 * et non au journal, où la reprise s'écrit parfois avant eux.
	 */
	public static function getCreditTakeover(\selling\Invoice|\invoicing\Invoicing $eDocument): float {

		$cPayment = self::getDepositPayments(self::getDeposits($eDocument));
		$soldIds = self::getPaymentsSoldInRegister($cPayment);

		$advance = $cPayment
			->find(fn(\payment\Payment $ePayment) => in_array($ePayment['id'], $soldIds, TRUE) === FALSE)
			->sum('amountIncludingVat');

		return round(max(-$advance, 0.0), 2);

	}

	/**
	 * Ce que des lignes créditent au 4191 et débitent au 44587, au signe de getAdvanceBalance().
	 *
	 * @return array{float, float}
	 */
	private static function getItemsBalance(array $items): array {

		$advance = 0.0;
		$vat = 0.0;

		foreach($items as $item) {

			$amount = (float)$item[self::FEC_COLUMN_CREDIT] - (float)$item[self::FEC_COLUMN_DEBIT];

			if(\account\AccountLabelLib::isFromClass($item[self::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)) {
				$advance = round($advance + $amount, 2);
			} else if(\account\AccountLabelLib::isFromClass($item[self::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS)) {
				$vat = round($vat - $amount, 2);
			}

		}

		return [$advance, $vat];

	}

	/** Le montant des acomptes que des lignes soldent, reçus au 4191 ou versés au 409. */
	private static function getItemsAdvance(array $items): float {

		$advance = 0.0;

		foreach($items as $item) {
			if(\account\AccountLabelLib::isFromClasses($item[self::FEC_COLUMN_ACCOUNT_LABEL], [\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEPOSIT_CLASS])) {
				$advance += (float)$item[self::FEC_COLUMN_DEBIT] - (float)$item[self::FEC_COLUMN_CREDIT];
			}
		}

		return abs(round($advance, 2));

	}

	/** Ce que les règlements par la cagnotte importés ont débité au compte de la cagnotte, quand il tombe sous 4191. */
	private static function getWalletAdvance(\Collection $cPayment): float {

		$walletAccount = (string)\structure\Structure::getConnected()->conf(\selling\Configuration::class)['walletCustomerAccountNumber'];

		if($walletAccount === '' or \account\AccountLabelLib::isFromClass($walletAccount, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS) === FALSE) {
			return 0.0;
		}

		$amount = 0.0;

		foreach($cPayment as $ePayment) {

			if($ePayment['methodWallet']->notEmpty() and $ePayment['accountingHash'] !== NULL and self::isWalletWritten($ePayment)) {
				$amount = round($amount + abs((float)$ePayment['amountIncludingVat']), 2);
			}

		}

		return $amount;

	}

	/** Les empreintes des règlements et de leurs lignes de caisse. */
	public static function getHashes(\Collection $cPayment): array {

		if($cPayment->empty()) {
			return [];
		}

		return array_merge(
			$cPayment->getColumn('accountingHash'),
			\cash\Cash::model()
				->whereAccountingHash('!=', NULL)
				->wherePayment('IN', $cPayment->getIds())
				->getColumn('accountingHash')
		);

	}

	/**
	 * Le solde créditeur du 4191 et débiteur du 44587 des écritures de ces empreintes ou de ces pièces.
	 *
	 * @return array{float, float}
	 */
	private static function getAdvanceBalance(array $hashes, array $documents): array {

		if($hashes === [] and $documents === []) {
			return [0.0, 0.0];
		}

		$advance = 0.0;
		$vat = 0.0;

		$cOperation = new \Collection();

		foreach(['hash' => array_values(array_unique($hashes)), 'document' => $documents] as $property => $values) {

			if($values === []) {
				continue;
			}

			$cOperation->mergeCollection(\journal\Operation::model()
				->select(['id', 'accountLabel', 'type', 'amount'])
				->where($property, 'IN', $values)
				->where('accountLabel LIKE "'.\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%" OR accountLabel LIKE "'.\account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS.'%"')
				->getCollection(index: 'id'));

		}

		foreach($cOperation as $eOperation) {

			$sign = ($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1;

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)) {
				$advance = round($advance + $sign * $eOperation['amount'], 2);
			} else {
				$vat = round($vat - $sign * $eOperation['amount'], 2);
			}

		}

		return [$advance, $vat];

	}

	/**
	 * Écrit la pièce propre de chaque finale de `$from` à `$to` qui l'attend, et rend ce qui a été écrit.
	 *
	 * @return list<array{document: \selling\Invoice|\invoicing\Invoicing, date: string, occurredAt: string}>
	 */
	public static function writeMissing(\structure\Structure $eStructure, string $from, string $to, ?\Collection $cConfigurationHistory = NULL): array {

		$written = [];
		$cConfigurationHistory ??= \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');
		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$cPaymentMethod = \payment\MethodLib::getByStructure($eStructure, NULL, FALSE);

		foreach(self::getMissing($from, $to) as $eDocument) {

			$result = self::write($eStructure, $eDocument, $cFinancialYear, $cPaymentMethod, cConfigurationHistory: $cConfigurationHistory);

			if($result !== NULL) {
				$written[] = ['document' => $eDocument] + $result;
			}

		}

		return $written;

	}

	/**
	 * Les finales de `$from` à `$to` qui attendent leur pièce, et que rien ne permet d'écrire sans compter la vente deux
	 * fois (FecTakeoverCarriedLib) : writeMissing() les laisse, à reprendre à la main.
	 *
	 * @return list<array{document: \selling\Invoice|\invoicing\Invoicing, refusal: string}>
	 */
	public static function getRefused(string $from, string $to): array {

		$refused = [];
		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		foreach(self::getMissing($from, $to) as $eDocument) {

			$refusal = FecTakeoverCarriedLib::get($eDocument, $cFinancialYear)['refusal'] ?? NULL;

			if($refusal !== NULL) {
				$refused[] = ['document' => $eDocument, 'refusal' => $refusal];
			}

		}

		return $refused;

	}

	/**
	 * Écrit la contre-passation de chaque finale électronique dont la reprise a débité le 4191 de plus que ses acomptes ne
	 * l'ont crédité (getReport(), `reprise en trop`), quand elle solde exactement ce que la lecture trouve ouvert. Une
	 * finale dont la contre-passation ne le solde pas reste à reprendre à la main, et la lecture la garde.
	 *
	 * @return list<array{document: \invoicing\Invoicing, date: string, occurredAt: string}>
	 */
	public static function writeExcess(\structure\Structure $eStructure): array {

		$written = [];
		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$cPaymentMethod = \payment\MethodLib::getByStructure($eStructure, NULL, FALSE);
		$cConfigurationHistory = \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');

		foreach(self::getReport() as $line) {

			if($line['mechanism'] !== 'reprise en trop' or $line['type'] !== 'invoicing') {
				continue;
			}

			$eDocument = \invoicing\Invoicing::model()
				->select(\invoicing\Invoicing::getSelection())
				->whereId($line['id'])
				->get();

			if(self::hasPiece($eDocument)) {
				continue;
			}

			$result = self::write($eStructure, $eDocument, $cFinancialYear, $cPaymentMethod, expected: [$line['advance'], $line['vat']], cConfigurationHistory: $cConfigurationHistory);

			if($result !== NULL) {
				$written[] = ['document' => $eDocument] + $result;
			}

		}

		return $written;

	}

	/**
	 * Deux imports lancés ensemble liraient chacun la reprise manquante : le second attend ici le COMMIT du premier, puis lit
	 * sa pièce (comme ImportLib::isImportedMeanwhile() pour les autres pièces). Une facture annulée ou refusée depuis la
	 * lecture de l'import n'a plus de pièce, et ses lignes ne se calculent plus.
	 *
	 * @param array{float, float}|null $expected Pour une contre-passation, le 4191 et le 44587 que la lecture trouve ouverts
	 * @return array{date: string, occurredAt: string}|null
	 */
	public static function write(\structure\Structure $eStructure, \selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear, \Collection $cPaymentMethod, ?array $expected = NULL, ?\Collection $cConfigurationHistory = NULL): ?array {

		$isInvoice = ($eDocument instanceof \selling\Invoice);

		\journal\Operation::model()->beginTransaction();

			$isWritable = (
				$eDocument->model()->reloadForUpdate($eDocument, [$isInvoice ? 'status' : 'pdpStatus']) and
				($isInvoice ? $eDocument['status'] === \selling\Invoice::GENERATED : $eDocument->isDead() === FALSE) and
				self::hasPieceForUpdate($eDocument) === FALSE
			);

			$written = $isWritable ? self::writePiece($eStructure, $eDocument, $cFinancialYear, $cPaymentMethod, $expected, $cConfigurationHistory) : NULL;

		\journal\Operation::model()->commit();

		return $written;

	}

	/** Voir write(), qui verrouille la facture. */
	private static function writePiece(\structure\Structure $eStructure, \selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear, \Collection $cPaymentMethod, ?array $expected, ?\Collection $cConfigurationHistory): ?array {

		if($expected === NULL) {

			$carried = FecTakeoverCarriedLib::get($eDocument, $cFinancialYear);

			if($carried !== NULL) {
				return FecTakeoverCarriedLib::write($eStructure, $eDocument, $carried, $cPaymentMethod, self::getDescription($eDocument), $cConfigurationHistory);
			}

		}

		$piece = self::prepare($eStructure, $eDocument, $cFinancialYear, $expected);

		if(
			$piece === NULL or
			ImportLib::importDepositTakeover($piece['eFinancialYear'], $eDocument, $piece['items'], $piece['cAccount'], $cPaymentMethod, $piece['occurredAt'], $cConfigurationHistory) === FALSE
		) {
			return NULL;
		}

		return ['date' => $piece['date'], 'occurredAt' => $piece['occurredAt']];

	}

	/**
	 * Les lignes de la pièce propre, sa date et l'exercice qui la reçoit. NULL quand rien n'est à reprendre, ou qu'aucun
	 * exercice ouvert ne peut la recevoir.
	 *
	 * @param array{float, float}|null $expected Voir write()
	 * @return array{items: array, date: string, occurredAt: string, eFinancialYear: \financialYear\FinancialYear, cAccount: \Collection}|null
	 */
	private static function prepare(\structure\Structure $eStructure, \selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear, ?array $expected = NULL): ?array {

		$isExcess = ($expected !== NULL);
		$description = self::getDescription($eDocument, $isExcess);

		$generate = fn(\Collection $cAccount, string $date) => $isExcess ?
			new FecTakeoverLib($cAccount)->generateExcess($eDocument, $date, $description) :
			new FecTakeoverLib($cAccount)->generate($eDocument, $date, $description);

		// Les lignes à la date de la finale décident de la date de la pièce, qui les réécrit ensuite à la sienne
		$eFinancialYearFinal = \financialYear\FinancialYearLib::getFinancialYearForDate($eDocument['date'], $cFinancialYear);
		$items = $generate(\account\AccountLib::deferred($eStructure, $eFinancialYearFinal), $eDocument['date']);

		if($items === []) {
			return NULL;
		}

		if($isExcess and self::getItemsBalance($items) !== [-$expected[0], -$expected[1]]) {
			return NULL;
		}

		$dates = self::getDates($eDocument, $items, $cFinancialYear);

		if($dates === NULL) {
			return NULL;
		}

		[$date, $occurredAt] = $dates;

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, $cFinancialYear);
		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		if($date !== $eDocument['date']) {
			$items = $generate($cAccount, $date);
		}

		return ['items' => $items, 'date' => $date, 'occurredAt' => $occurredAt, 'eFinancialYear' => $eFinancialYear, 'cAccount' => $cAccount];

	}

}
?>
