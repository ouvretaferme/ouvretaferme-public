<?php
namespace preaccounting;

/**
 * La fenêtre de l'import où les ventes livrées sans règlement reçoivent le leur, chacune dans sa ligne, par un seul
 * enregistrement.
 */
class SaleTaskLib {

	/**
	 * Pose sur chaque vente `cMethod`, les moyens de paiement qu'elle peut recevoir. Vide, son règlement ne se renseigne
	 * pas ici : la vente est fermée, ou la personne n'a pas le droit de la modifier.
	 */
	public static function fillMethods(\structure\Structure $eStructure, \Collection $cSale): void {

		\pass\PaymentLib::fillPaymentMode($cSale);

		foreach($cSale as $eSale) {
			$eSale['cMethod'] = self::isUpdatable($eSale) ?
				\payment\MethodLib::getForManualPayment($eStructure, $eSale['customer']) :
				new \Collection();
		}

	}

	/**
	 * Enregistre la fenêtre en une fois : chaque vente dont un moyen a été choisi est réglée au jour indiqué, celles
	 * que la roue écarte sont ignorées. Une ligne laissée vide reste à traiter, et un seul refus n'enregistre rien.
	 *
	 * @param \Collection $cSale Les ventes que la fenêtre montre
	 * @param array $choices Les moyens choisis, par vente : un, ou deux quand le règlement est réparti
	 * @param array $amounts Le montant du premier des deux règlements, par vente
	 * @param array $dates Le jour de réception de chaque règlement, par vente
	 * @param array $ignores `sale` ou `customer`, par vente
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection} les ventes réglées, les ventes et les clients ignorés
	 */
	public static function save(\structure\Structure $eStructure, \Collection $cSale, array $choices, array $amounts, array $dates, array $ignores): array {

		$fw = new \FailWatch();

		$choices = array_filter(
			array_map(fn(mixed $ids): array => array_map(intval(...), array_values((array)$ids)), array_diff_key($choices, $ignores)),
			fn(array $ids, int $saleId): bool => (array_filter($ids) !== [] or (count($ids) > 1 and ($amounts[$saleId] ?? '') !== '')),
			ARRAY_FILTER_USE_BOTH
		);

		$saleIds = $cSale->getIds();

		if($choices === [] and $ignores === []) {
			\Fail::log('preaccounting\Sale::paymentMethod.empty', wrapper: 'method['.first($saleIds).']');
		}

		// Une vente réglée depuis l'affichage n'est plus dans la liste
		if(array_diff(array_keys($choices + $ignores), $saleIds) !== []) {
			\payment\Payment::fail('concurrent');
		}

		$fw->validate();

		// Tout l'élément, que les étapes du règlement lisent
		$cSaleWritten = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereStructure($eStructure)
			->whereId('IN', array_keys($choices + $ignores))
			->getCollection(index: 'id');

		\pass\PaymentLib::fillPaymentMode($cSaleWritten);

		foreach($ignores as $saleId => $ignore) {
			match($ignore) {
				'sale' => $cSaleWritten[$saleId]->validate('canWrite', 'acceptAccountingIgnore'),
				'customer' => $eStructure->validate('canWriteSelling'),
				default => throw new \NotExpectedAction('Invalid ignore')
			};
		}

		$payments = [];

		// Hors de la transaction : une carte SumUp cherche la sienne chez le prestataire, qui ne fait attendre aucun verrou
		foreach($choices as $saleId => $methodIds) {

			$eSale = $cSaleWritten[$saleId];
			$eSale->validate('canUpdatePayment', 'acceptUpdatePayment', 'acceptManualPayment');

			$lines = self::getLines($eSale, $methodIds, $amounts[$saleId] ?? NULL);

			if($lines === []) {
				\Fail::log('preaccounting\Sale::paymentMethod.split', wrapper: 'method['.$saleId.']');
				continue;
			}

			$paidAts = array_slice(array_pad(array_values((array)($dates[$saleId] ?? [])), count($lines), ''), 0, count($lines));
			$error = self::getPaidAtError($paidAts);

			if($error !== NULL) {
				\payment\Payment::fail('paidAt.'.$error, wrapper: 'method['.$saleId.']');
				continue;
			}

			$state = \payment\PaymentTransactionLib::getState($eSale);

			$payments[$saleId] = [
				\payment\PaymentTransactionLib::prepare($eSale, self::getInput($eSale, $lines, $paidAts), 'form'),
				$state
			];

		}

		$fw->validate();

		$cSalePaid = new \Collection();
		$cSaleIgnored = new \Collection();
		$cCustomerIgnored = new \Collection();

		\payment\Payment::model()->beginTransaction();

		try {

			foreach($payments as $saleId => [$cPayment, $state]) {

				$eSale = $cSaleWritten[$saleId];

				\payment\PaymentTransactionLib::replaceCollection($eSale, $cPayment, ['externalId'], $state);

				$fw->validate();

				\payment\LinkLib::deleteOverpaidByElement($eSale);

				$cSalePaid[] = $eSale;

			}

			foreach($ignores as $saleId => $ignore) {

				$eSale = $cSaleWritten[$saleId];

				if($ignore === 'sale') {

					\selling\SaleLib::ignoreAccounting($eSale);
					$cSaleIgnored[] = $eSale;

				} else {
					PaymentTaskLib::ignoreCustomer($eStructure, $eSale['customer'], $cCustomerIgnored);
				}

			}

		} catch(\Throwable $e) {
			\payment\Payment::model()->rollBack();
			throw $e;
		}

		\payment\Payment::model()->commit();

		return [$cSalePaid, $cSaleIgnored, $cCustomerIgnored];

	}

	private static function isUpdatable(\selling\Sale $eSale): bool {

		return (
			$eSale->canUpdatePayment() and
			$eSale->acceptUpdatePayment() and
			$eSale->acceptManualPayment()
		);

	}

	/** @return list<array{0: int, 1: float}> le moyen et le montant de chaque règlement, vide si la répartition est incomplète */
	private static function getLines(\selling\Sale $eSale, array $methodIds, ?string $amountFirst): array {

		$total = round($eSale['priceIncludingVat'], 2);

		if(count($methodIds) === 1) {
			return [[$methodIds[0], $total]];
		}

		$amount = round((float)var_filter($amountFirst, '?float'), 2);

		if(
			count($methodIds) !== 2 or
			in_array(0, $methodIds, TRUE) or
			$amount <= 0.0 or
			$amount >= $total
		) {
			return [];
		}

		return [
			[$methodIds[0], $amount],
			[$methodIds[1], round($total - $amount, 2)],
		];

	}

	private static function getPaidAtError(array $paidAts): ?string {

		foreach($paidAts as $paidAt) {

			if($paidAt === '') {
				return 'empty';
			}

			if(is_string($paidAt) === FALSE or \Filter::check('date', $paidAt) === FALSE) {
				return 'check';
			}

			if($paidAt > \Clock::date()) {
				return 'future';
			}

		}

		return NULL;

	}

	/**
	 * Les règlements tels que le formulaire de la vente les enverrait. Le règlement attendu laisse sa place au premier, et
	 * celui qui a échoué chez le prestataire reste tel qu'il est.
	 */
	private static function getInput(\selling\Sale $eSale, array $lines, array $paidAts): array {

		$input = ['payment' => [], 'id' => $eSale['id'], 'method' => [], 'status' => [], 'amountIncludingVat' => [], 'paidAt' => []];

		$add = function(string $payment, int $method, string $status, ?float $amount, ?string $paidAt) use(&$input): void {
			$input['payment'][] = $payment;
			$input['method'][] = (string)$method;
			$input['status'][] = $status;
			$input['amountIncludingVat'][] = (string)$amount;
			$input['paidAt'][] = (string)$paidAt;
		};

		$cPaymentPosted = \payment\PaymentTransactionLib::getAll($eSale)->find(fn($ePayment) => $ePayment->acceptUpdate());
		$paymentIdsWaiting = $cPaymentPosted->find(fn($ePayment) => $ePayment['status'] === \payment\Payment::NOT_PAID)->getIds();

		foreach($lines as $position => [$method, $amount]) {
			$add((string)array_shift($paymentIdsWaiting), $method, \payment\Payment::PAID, $amount, $paidAts[$position]);
		}

		foreach($cPaymentPosted->find(fn($ePayment) => $ePayment['status'] === \payment\Payment::FAILED) as $ePayment) {
			$add((string)$ePayment['id'], $ePayment['method']['id'], $ePayment['status'], $ePayment['amountIncludingVat'], NULL);
		}

		// La ligne qui sert de gabarit au formulaire
		$input['payment'][] = '';

		return $input;

	}

}
?>
