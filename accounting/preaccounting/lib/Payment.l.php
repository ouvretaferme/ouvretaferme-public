<?php
namespace preaccounting;

Class PaymentLib {

	/**
	 * Les règlements dont la pièce ne porte pas leur date, avec celle qu'elle porte (FecPaymentLib::getEntryDate()) : le
	 * mois où l'import les écrit n'est pas celui où ils sont notés. Un règlement ordinaire prend d'habitude la date de son
	 * mouvement au rapprochement ; un règlement clos garde la sienne (`\payment\PaymentTransactionLib::updateCashflow()`),
	 * celui d'une facture d'acompte surtout.
	 *
	 * Un règlement à importer dont le mouvement attend dans un exercice clos n'y est pas : il n'entrera jamais, et la ligne
	 * qui dit sa correction reste au mois où il est noté (ImportLib::IGNORED_FINANCIAL_YEAR_CLOSED).
	 *
	 * @param $eFinancialYearToImport Seulement ceux qui restent à importer, notés dans cet exercice et reçus hors de lui, ou
	 * l'inverse : les seuls qui changent ce que l'exercice a encore à importer
	 * @return array<int, string>
	 */
	public static function getEntryDates(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYearToImport = new \financialYear\FinancialYear()): array {

		$cFinancialYear = $eStructure->offsetExists('cFinancialYear') ? $eStructure['cFinancialYear'] : \financialYear\FinancialYearLib::getAll();

		$paymentIds = array_keys(self::getCashflowDatesMoved($eStructure, $eFinancialYearToImport));

		if($paymentIds === []) {
			return [];
		}

		$cPayment = new \payment\PaymentModel()
			->select(self::getEntryDateSelection())
			->whereId('IN', $paymentIds)
			->getCollection();

		FecPaymentLib::fillEntryDate($cPayment, $cFinancialYear);

		$entryDates = [];

		foreach($cPayment as $ePayment) {

			if($ePayment['accountingHash'] === NULL and ImportLib::getFinancialYearClosed($ePayment)->notEmpty()) {
				continue;
			}

			$entryDate = FecPaymentLib::getEntryDate($ePayment, $cFinancialYear);

			if($entryDate !== $ePayment['paidAt']) {
				$entryDates[$ePayment['id']] = $entryDate;
			}

		}

		return $entryDates;

	}

	/**
	 * Ce que FecPaymentLib::getEntryDate() et ImportLib::getFinancialYearClosed() lisent d'un règlement, sans les articles,
	 * les fiches ni l'historique de ResumeLib::getPaymentSelection() : la date se lit sur des écrans qui n'écrivent rien.
	 */
	private static function getEntryDateSelection(): array {

		$delegatePayments = fn(string $property) => new \payment\PaymentModel()
			->select(\payment\Payment::model()->getProperties())
			->delegateCollection($property, 'id');

		return \payment\Payment::model()->getProperties() + [
			'cashflow' => ['id', 'date', 'status'],
			'methodWallet' => ['id'],
			'invoice' => \selling\Invoice::model()->getProperties() + ['cPayment' => $delegatePayments('invoice')],
			'invoicing' => \invoicing\Invoicing::model()->getProperties() + [
				// Sans son contenu, la facture électronique prend la date de sa facture de vente (FecLib::getDocumentDate())
				'invoice' => ['date'],
				'cPayment' => \payment\PaymentTransactionLib::delegateByInvoicing(),
			],
			'sale' => \selling\Sale::model()->getProperties() + [
				'customer' => ['accountingNature', 'accountingIgnoredAt'],
				'cPayment' => $delegatePayments('sale'),
			],
		];

	}

	/**
	 * Les règlements rapprochés d'un mouvement bancaire d'une autre date que la leur, avec celle du mouvement. Le mouvement
	 * vit dans la base de la structure et le règlement dans la base commune : deux requêtes, sans jointure.
	 *
	 * @param $eFinancialYearToImport Voir getEntryDates()
	 * @return array<int, string>
	 */
	private static function getCashflowDatesMoved(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYearToImport = new \financialYear\FinancialYear()): array {

		$cPayment = new \payment\PaymentModel()
			->select(['id', 'cashflow', 'paidAt'])
			->whereStructure($eStructure)
			->whereStatus(\payment\Payment::PAID)
			->whereSource('IN', [\payment\Payment::SALE, \payment\Payment::INVOICE, \payment\Payment::INVOICING])
			->whereCashflow('!=', NULL)
			->whereCash(NULL)
			->wherePaidAt('!=', NULL)
			->whereAccountingHash(NULL, if: $eFinancialYearToImport->notEmpty())
			->getCollection();

		if($cPayment->empty()) {
			return [];
		}

		$cCashflow = \bank\Cashflow::model()
			->select(['id', 'date'])
			->whereId('IN', $cPayment->getColumnCollection('cashflow')->getIds())
			->getCollection(index: 'id');

		$dates = [];

		foreach($cPayment as $ePayment) {

			$cashflowId = $ePayment['cashflow']['id'];

			if($cCashflow->offsetExists($cashflowId) === FALSE) {
				continue;
			}

			$date = $cCashflow[$cashflowId]['date'];

			if(
				$date !== $ePayment['paidAt'] and (
					$eFinancialYearToImport->empty() or
					\financialYear\FinancialYearLib::isDateInFinancialYear($date, $eFinancialYearToImport) !== \financialYear\FinancialYearLib::isDateInFinancialYear($ePayment['paidAt'], $eFinancialYearToImport)
				)
			) {
				$dates[$ePayment['id']] = $date;
			}

		}

		return $dates;

	}

	/**
	 * Les documents réglés dans la période, par source : ceux d'un règlement rapproché que l'export à
	 * l'engagement écrit à la date de son mouvement bancaire, quelle que soit celle du document.
	 */
	public static function getDocumentIdsPaidBetween(\structure\Structure $eStructure, string $from, string $to): array {

		$moved = self::getCashflowDatesMoved($eStructure);
		$movedIn = array_keys(array_filter($moved, fn(string $date) => $date >= $from and $date <= $to));

		$periods = [fn() => $this
			->wherePaidAt('BETWEEN', [$from, $to])
			->whereId('NOT IN', fn() => array_keys($moved), if: $moved !== [])];

		if($movedIn !== []) {
			$periods[] = fn() => $this->whereId('IN', $movedIn);
		}

		$cPayment = new \payment\PaymentModel()
			->select(['source', 'sale', 'invoice', 'invoicing'])
			->whereStructure($eStructure)
			->whereStatus(\payment\Payment::PAID)
			->whereSource('IN', [\payment\Payment::SALE, \payment\Payment::INVOICE, \payment\Payment::INVOICING])
			->whereCashflow('!=', NULL)
			->whereCash(NULL)
			->or(...$periods)
			->getCollection();

		$ids = [
			\payment\Payment::SALE => [],
			\payment\Payment::INVOICE => [],
			\payment\Payment::INVOICING => [],
		];

		foreach($cPayment as $ePayment) {
			$ids[$ePayment['source']][] = $ePayment[$ePayment['source']]['id'];
		}

		return array_map(array_unique(...), $ids);

	}

	/**
	 * Les règlements d'un document tels que l'export les ventile : le mouvement rapproché avec ce que
	 * Payment::getAccountingGap() lit pour juger l'écart de la pièce de règlement (D9), sans la charge
	 * de Cashflow::getSelection().
	 */
	public static function getSelectionForDocument(): array {

		return \payment\Payment::getSelection() + [
			'cashflow' => [
				'id', 'date', 'amount', 'type', 'memo',
				'account' => ['accountNumber'],
				'cReconciliation' => new \bank\ReconciliationModel()
					->select(['id', 'amount', 'accountingHash'])
					->delegateCollection('cashflow'),
				'cOperationCashflow' => \journal\OperationCashflowLib::delegateByCashflow(),
			],
			'methodWallet' => ['amount', 'source'],
		];

	}

	/**
	 * Le règlement que porte un groupe d'écritures. Un hash n'est unique que dans sa structure : dans la base commune,
	 * sans cette borne, le règlement d'une autre structure qui porte le même hash serait rendu.
	 */
	public static function getByHash(\structure\Structure $eStructure, string $hash): \payment\Payment {

		return \payment\Payment::model()
			->select(\payment\Payment::getSelection() + [
					'invoice' => \selling\InvoiceElement::getSelection() + [
						'customer' => ['legalName', 'name', 'type']
						],
					'sale' => ['document', 'deliveredAt', 'priceIncludingVat', 'customer' => ['legalName', 'name', 'type']]
				])
			->whereStructure($eStructure)
			->whereAccountingHash($hash)
			->get();

	}

}
