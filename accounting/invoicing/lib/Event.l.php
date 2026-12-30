<?php
namespace invoicing;

class EventLib extends EventCrud {

	/**
	 * Construit le bloc `reported_data` (MDG-43) d'un événement fr:206, une entrée par sens (MAPTTC, MNATTC) et par taux :
	 * un montant (MDT-215) demande son taux de TVA (MDT-224, règles de gestion 3.1, P1.18).
	 */
	public static function buildPartialApprovalReportedData(Invoicing $eInvoicing, array $approvedLineIds): array {

		$reportedData = [];

		foreach(self::getPartialApprovalByRate($eInvoicing, $approvedLineIds) as $rate => $amountsByCode) {

			foreach($amountsByCode as $typeCode => $amounts) {
				$reportedData[] = [
					'currency_code' => 'EUR',
					'amount' => $amounts['total'],
					'type_code' => $typeCode,
					'value_percent' => (float)$rate,
				];
			}

		}

		return $reportedData;

	}

	/**
	 * Les montants que le panneau montre avant l'envoi : ce qui est approuvé et refusé, tous taux réunis, à côté de ce que
	 * la facture déclare. Celle-ci se lit sur ses totaux et non sur la somme des deux autres, qui s'en écarte quand la
	 * ventilation ne fait pas le TTC.
	 *
	 * `hasApproved` dit si un montant approuvé part à un taux au moins : le total peut être nul quand les taux se compensent.
	 *
	 * @return array{approved: array, refused: array, invoice: array, hasApproved: bool} Les trois premiers en `items`,
	 * `adjustment`, `vat` et `total`.
	 */
	public static function getPartialApprovalAmounts(Invoicing $eInvoicing, array $approvedLineIds): array {

		$amountsByRate = self::getPartialApprovalByRate($eInvoicing, $approvedLineIds);

		$getSum = function(string $typeCode) use($amountsByRate): array {

			$amounts = array_column($amountsByRate, $typeCode);

			$items = round(array_sum(array_column($amounts, 'items')), 2);
			$adjustment = round(array_sum(array_column($amounts, 'adjustment')), 2);
			$total = round(array_sum(array_column($amounts, 'total')), 2);

			return [
				'items' => $items,
				'adjustment' => $adjustment,
				'vat' => round($total - $items - $adjustment, 2),
				'total' => $total,
			];

		};

		return [
			'approved' => $getSum(InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT),
			'refused' => $getSum(InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT),
			'invoice' => [
				'items' => $eInvoicing->getLinesAmount(),
				'adjustment' => round($eInvoicing->getChargesAmount() - $eInvoicing->getAllowancesAmount(), 2),
				'vat' => (float)$eInvoicing['vat'],
				'total' => (float)$eInvoicing['priceIncludingVat'],
			],
			'hasApproved' => array_any(
				$amountsByRate,
				fn(array $amounts) => ($amounts[InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT]['total'] ?? 0.0) !== 0.0
			),
		];

	}

	/**
	 * Ce qu'une approbation partielle approuve et refuse à chaque taux : le HT des articles, la part des remises et des
	 * frais de l'en-tête (BG-20, BG-21), négative pour une remise, et le TTC.
	 *
	 * Approuvé et refusé font ensemble le TTC que la facture déclare à ce taux, et les remises et les frais se partagent
	 * selon le HT de chaque côté. La norme ne dit rien de l'un ni de l'autre, ce sont des choix du produit (décidés les
	 * 2026-12-22 et 2026-12-26). Les montants se calculent sur les seules lignes quand la facture ne ventile pas leur
	 * taux, ou quand elle n'a ni remise ni frais et que la base d'un taux partagé s'écarte des lignes de plus qu'un
	 * arrondi : une ligne manque alors, et il n'y a rien à partager.
	 *
	 * @return array<string, array<string, array{items: float, adjustment: float, total: float}>> Par taux, puis par sens.
	 */
	private static function getPartialApprovalByRate(Invoicing $eInvoicing, array $approvedLineIds): array {

		$itemsByRate = [];
		$itemsByCode = [];

		foreach($eInvoicing['cLine'] as $eLine) {

			if($eLine->isAccountable() === FALSE) {
				continue;
			}

			$typeCode = in_array($eLine['id'], $approvedLineIds) ?
				InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT :
				InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT;

			$itemsByRate[(string)($eLine['vatRate'] ?? 0.0)][$typeCode][] = (float)$eLine['netPriceExcludingVat'];
			$itemsByCode[$typeCode][] = (float)$eLine['netPriceExcludingVat'];

		}

		$declaredByRate = self::getDeclaredAmounts($eInvoicing);

		// Le taux d'une remise ou de frais n'est pas gardé : leur montant à un taux est l'écart entre sa base et ses lignes
		// (BR-S-8)
		$isAdjusted = ($eInvoicing->getAllowances() !== [] or $eInvoicing->getCharges() !== []);

		// Des frais peuvent être seuls à leur taux, sans aucune ligne
		$itemsByRate += array_fill_keys(array_keys($declaredByRate), []);

		$amountsByRate = [];

		foreach($itemsByRate as $rate => $items) {

			$amountsByRate[$rate] = array_map(function(array $prices) use($rate): array {

				$amount = round(array_sum($prices), 2);

				return ['items' => $amount, 'adjustment' => 0.0, 'total' => \util\AmountUi::fromExcluding($amount, (float)$rate)];

			}, $items);

			if(isset($declaredByRate[$rate]) === FALSE) {
				continue;
			}

			$weights = self::getPartialApprovalWeights($items);

			if($weights === [] and $isAdjusted) {
				$weights = self::getPartialApprovalWeights($itemsByCode);
			}

			if(
				count($weights) === 1 or (
					count($weights) === 2 and
					($isAdjusted or self::isSumOfLines($declaredByRate[$rate]['amountExcludingVat'], array_merge(...array_values($items))))
				)
			) {
				$amountsByRate[$rate] = self::shareDeclaredAmount($amountsByRate[$rate], $declaredByRate[$rate], $weights, (float)$rate, $isAdjusted);
			}

		}

		return $amountsByRate;

	}

	/**
	 * Ce que pèse chaque côté dans le partage d'un taux : son HT, en valeur absolue pour que des lignes de signes opposés
	 * n'amplifient pas une remise. Un côté sans montant n'y a pas de part, une ligne à 0 € refusée laisse tout à
	 * l'approuvé, sauf s'il a toutes les lignes : il prend alors tout, même quand elles s'annulent.
	 *
	 * @param array<string, float[]> $items Le HT des lignes de chaque sens.
	 * @return array<string, float> Vide quand rien ne dit comment partager.
	 */
	private static function getPartialApprovalWeights(array $items): array {

		if(count($items) === 1) {
			return array_fill_keys(array_keys($items), 1.0);
		}

		return array_filter(array_map(fn(array $prices) => abs(round(array_sum($prices), 2)), $items));

	}

	/**
	 * Partage ce que la facture déclare à un taux : l'approuvé se calcule et le refusé est ce qui reste, ou le seul côté qui
	 * pèse prend tout. Sans remise ni frais, l'écart entre la base et les lignes est un arrondi du vendeur, qui reste dans
	 * les articles.
	 */
	private static function shareDeclaredAmount(array $amounts, array $declared, array $weights, float $vatRate, bool $isAdjusted): array {

		$codeApproved = InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT;
		$codeRefused = InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT;

		$gap = round($declared['amountExcludingVat'] - array_sum(array_column($amounts, 'items')), 2);
		$total = $declared['amountIncludingVat'];

		// Un taux sans ligne n'a encore aucun côté
		foreach(array_keys($weights) as $typeCode) {
			$amounts[$typeCode] ??= ['items' => 0.0, 'adjustment' => 0.0, 'total' => 0.0];
		}

		if(count($weights) === 2) {

			$share = $isAdjusted ? round($gap * $weights[$codeApproved] / array_sum($weights), 2) : 0.0;

			$amounts[$codeApproved]['adjustment'] = $share;
			$amounts[$codeApproved]['total'] = \util\AmountUi::fromExcluding($amounts[$codeApproved]['items'] + $share, $vatRate);

			$gap = round($gap - $share, 2);
			$total = round($total - $amounts[$codeApproved]['total'], 2);

		}

		$codeRest = isset($weights[$codeRefused]) ? $codeRefused : $codeApproved;
		$property = $isAdjusted ? 'adjustment' : 'items';

		$amounts[$codeRest][$property] = round($amounts[$codeRest][$property] + $gap, 2);
		$amounts[$codeRest]['total'] = $total;

		return $amounts;

	}

	/**
	 * La base et le TTC que la ventilation de la facture déclare à chaque taux (BT-116, et BT-116 + BT-117). Un même taux
	 * peut y figurer plusieurs fois.
	 *
	 * @return array<string, array{amountExcludingVat: float, amountIncludingVat: float}>
	 */
	private static function getDeclaredAmounts(Invoicing $eInvoicing): array {

		$declaredByRate = [];

		foreach($eInvoicing['vatByRate'] ?? [] as ['vatRate' => $vatRate, 'amount' => $amount, 'vat' => $vat]) {

			$rate = (string)(float)$vatRate;

			$declaredByRate[$rate] ??= ['amountExcludingVat' => 0.0, 'amountIncludingVat' => 0.0];
			$declaredByRate[$rate]['amountExcludingVat'] = round($declaredByRate[$rate]['amountExcludingVat'] + $amount, 2);
			$declaredByRate[$rate]['amountIncludingVat'] = round($declaredByRate[$rate]['amountIncludingVat'] + $amount + $vat, 2);

		}

		return $declaredByRate;

	}

	/** Un vendeur qui arrondit ses lignes une à une s'écarte de sa base d'un demi-centime par ligne au plus. */
	private static function isSumOfLines(float $amountExcludingVat, array $prices): bool {
		return round(abs($amountExcludingVat - array_sum($prices)), 2) <= round(0.005 * count($prices), 3);
	}

	/**
	 * Normalise un bloc `reported_data` (MDG-43, API SuperPDP >= 1.28.0.beta) ou l'ancien
	 * bloc `amounts` (déprécié, conservé en lecture pour les events déjà enregistrés et les
	 * partenaires n'ayant pas encore basculé) en une liste uniforme ['type_code', 'net_amount'].
	 */
	public static function extractAmounts(array $detail): array {

		if(empty($detail['reported_data']) === FALSE) {
			return array_map(fn($entry) => [
				'type_code' => $entry['type_code'],
				'net_amount' => (float)($entry['amount'] ?? 0),
			], $detail['reported_data']);
		}

		return array_map(fn($entry) => [
			'type_code' => $entry['type_code'],
			'net_amount' => (float)$entry['net_amount'],
		], $detail['amounts'] ?? []);

	}

	/**
	 * Les montants de tous les blocs d'un événement, à la suite et sans les sommer : un bloc peut
	 * mêler plusieurs sens (cf. EventUi::getRelevantAmounts()), que seul le code de chaque montant distingue.
	 * Elle vit ici et non sur l'élément, comme Event::getEventNotes(), parce que extractAmounts() sert aussi
	 * à la synchronisation (SuperpdpSynchronizerLib).
	 */
	public static function extractEventAmounts(?array $details): array {

		$amounts = [];

		foreach(Event::getBlocks($details) as $detail) {
			array_push($amounts, ...self::extractAmounts($detail));
		}

		return $amounts;

	}

	/**
	 * Construit le bloc `notes` (MDG-39, MDT-126/G7.25) pour un commentaire expliquant
	 * un refus (fr:210) ou une suspension (fr:208)
	 * Différent des messages techniques générés par le PPF (irrecevabilité de flux, cf. EventUi::getNoteMessages()).
	 */
	public static function buildNote(string $content): array {

		return [[
			'contents' => [
				['content' => $content],
			],
		]];

	}

	public static function storeAttachment(array $file): array {

		if(empty($file['tmp_name']) or is_uploaded_file($file['tmp_name']) === FALSE) {
			throw new \FailAction('invoicing\Event::attachmentInvalid');
		}

		$content = file_get_contents($file['tmp_name']);

		$fileType = \media\UtilLib::detectFileType($content);

		if($fileType === NULL) {
			throw new \FailAction('invoicing\Event::attachmentInvalid');
		}

		$hash = NULL;

		if(new \media\InvoicingEventLib()->send(new OutgoingEvent(), $hash, $content, $fileType) === FALSE) {
			throw new \FailAction('invoicing\Event::attachmentInvalid');
		}

		return ['hash' => $hash, 'filename' => basename($file['name'] ?? 'attachment')];

	}

	public static function getAttachmentContent(Event $eEvent): ?string {

		if($eEvent['attachmentHash'] === NULL) {
			return NULL;
		}

		$path = \storage\DriverLib::directory().'/'.new \media\InvoicingEventUi()->getBasenameByHash($eEvent['attachmentHash']);

		return file_get_contents($path) ?: NULL;

	}

	/**
	 * Le dernier statut de la facture (`Event::getLast()`).
	 */
	public static function getLastByInvoicing(Invoicing $eInvoicing): Event {

		$eInvoicing->expects(['processingRule', 'direction', 'number', 'date']);

		$cEvent = Event::model()
			->select(Event::getSelection())
			->whereInvoicing($eInvoicing)
			->whereStatusCode('IN', InvoicingSetting::ALL_STATUSES)
			->sort(['createdAt' => SORT_DESC, 'partnerId' => SORT_DESC])
			->getCollection();

		return Event::getLast($cEvent, $eInvoicing->hasRecipient(), InvoicingLib::isNumberFirst($eInvoicing));

	}

	public static function getByInvoicing(Invoicing $eInvoicing): \Collection {

		return Event::model()
			->select(Event::getSelection())
			->whereInvoicing($eInvoicing)
			->whereStatusCode('IN', InvoicingSetting::ALL_STATUSES)
			->getCollection();

	}

	public static function delegateByInvoicing(): EventModel {

		return Event::model()
			->select(Event::getSelection())
			->whereStatusCode('IN', InvoicingSetting::ALL_STATUSES)
			->sort(['createdAt' => SORT_DESC, 'partnerId' => SORT_DESC])
			->delegateCollection('invoicing', 'id');

	}

	/**
	 * L'annulation retire de la plateforme un encaissement déjà déclaré, au jour de cet encaissement : c'est un choix,
	 * aucun texte lu ne dit le jour d'une annulation. Un encaissement encore en file ne s'annule pas, il ne part plus
	 * (`OutgoingEventLib::dispatch()`).
	 *
	 * @param bool $afterCommit Les annulations ne partent qu'au commit de l'appelant (`InvoicingLib::addEvent()`).
	 */
	public static function uncashPayments(Invoicing $eInvoicing, \Collection $cPayment, bool $afterCommit = FALSE): void {

		// Une facture refusée ou rejetée par la plateforme n'accepte plus d'événement d'encaissement :
		// l'annulation serait refusée, et l'exception empêcherait la suppression du règlement
		if($eInvoicing->acceptCashed() === FALSE) {
			return;
		}

		foreach($cPayment as $ePayment) {

			if($ePayment->acceptUncashInvoicing() === FALSE) {
				continue;
			}

			$cashedAt = self::getCashedDateByPayment($eInvoicing, $ePayment);

			$amounts = self::getAmountsByVat($ePayment, $eInvoicing);

			$reportedData = [];

			foreach($amounts as $vatRate => $amount) {

				$reportedData[] = [
					'currency_code' => 'EUR',
					'amount' => 0.0 - $amount,
					'type_code' => InvoicingSetting::AMOUNT_CASHED,
					'value_percent' => $vatRate,
					'date' => $cashedAt,
				];

			}

			\invoicing\InvoicingLib::addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_CASHED, ['reported_data' => $reportedData], afterCommit: $afterCommit);

			// Note : pas de recalcul ni d'update de partnerId car le paiement sera ensuite supprimé par l'appelant
		}

	}


	/**
	 * Le jour de l'encaissement qu'une annulation retire : celui que la plateforme a reçu avec la déclaration d'origine,
	 * retrouvée par l'identifiant qu'elle a rendu (`partnerId` du règlement, `superpdpEventId` de la file). Le `paidAt`
	 * du règlement ne suffit pas : un rapprochement bancaire le réécrit au jour du mouvement après la déclaration
	 * (`PaymentTransactionLib::updateCashflow()`), et l'annulation retirerait alors un encaissement que la plateforme n'a
	 * jamais reçu à ce jour. Une déclaration partie sans jour, avant qu'elle en porte un, ou absente de la file, laisse
	 * le `paidAt`, seul jour connu.
	 */
	private static function getCashedDateByPayment(Invoicing $eInvoicing, \payment\Payment $ePayment): string {

		$ePayment->expects(['paidAt', 'partnerId']);

		// Une déclaration encore en file partira au jour qu'elle porte déjà
		$eOutgoingEvent = OutgoingEvent::model()
			->select(['options'])
			->whereInvoicing($eInvoicing)
			->whereSuperpdpEventId($ePayment['partnerId'], if: $ePayment['partnerId'] !== NULL)
			->wherePayment($ePayment, if: $ePayment['partnerId'] === NULL)
			->whereStatusCode(InvoicingSetting::STATUS_CASHED)
			->whereStatus(OutgoingEvent::SENT, if: $ePayment['partnerId'] !== NULL)
			->sort(['id' => SORT_DESC])
			->limit(1)
			->get();

		if($eOutgoingEvent->notEmpty()) {

			$dates = array_filter(array_column($eOutgoingEvent['options']['reported_data'], 'date'));

			if($dates !== []) {
				return max($dates);
			}

		}

		return $ePayment['paidAt'];

	}

	/**
	 * Le remboursement d'une facture d'acompte se déclare sur elle, et non sur l'avoir qui le porte
	 * (`addCashEventByDepositRefund()`).
	 *
	 * @param bool $afterCommit L'encaissement ne part qu'au commit de l'appelant (`InvoicingLib::addEvent()`).
	 */
	public static function addCashEventByPayment(\payment\Payment $ePayment, \selling\Invoice|Invoicing $e, bool $afterCommit = FALSE): void {

		// Ce paiement a déjà été enregistré sur la PA
		if($ePayment['partnerId'] !== NULL) {
			return;
		}

		if($e instanceof Invoicing) {

			$eInvoicing = $e;

		} else {

			self::fillItems($e);

			$eInvoicing = $e['invoicing'];

		}

		$eInvoicing = InvoicingLib::getById($eInvoicing);

		$eInvoiceDeposit = \selling\InvoiceLib::getDepositByRefund($ePayment);

		if($eInvoiceDeposit->notEmpty()) {

			self::addCashEventByDepositRefund($ePayment, $eInvoicing, $eInvoiceDeposit, $afterCommit);

		} else {

			$reportedData = self::buildCashedReportedDataByPayment($ePayment, $e);

			\invoicing\InvoicingLib::addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_CASHED, ['reported_data' => $reportedData], ePayment: $ePayment, afterCommit: $afterCommit);

			if($eInvoicing['profile'] === Invoicing::DEPOSIT and $eInvoicing['invoice']->notEmpty()) {
				self::addCashEventByDeposit($eInvoicing, $afterCommit);
			}

		}

		\payment\PaymentTransactionLib::recalculate($eInvoicing);

	}

	/** Les articles des ventes de la facture, que la répartition d'un règlement par taux de TVA attend. */
	private static function fillItems(\selling\Invoice $eInvoice): void {

		$cItems = new \Collection();
		$eInvoice['cSale'] = \selling\SaleLib::getByIds($eInvoice['sales']);
		foreach($eInvoice['cSale']->getColumnCollection('cItem') as $itemCollection) {
			$cItems->mergeCollection($itemCollection);
		}
		$eInvoice['cItem'] = $cItems;

	}

	/**
	 * Le remboursement d'une facture d'acompte, noté sur son avoir : un encaissement négatif sur la facture d'acompte
	 * elle-même, qui suit son encaissement et ne part jamais sans lui. Rien ne part, sur aucune des deux
	 * factures, quand l'acompte n'est pas transmis, n'accepte plus d'encaissement ou n'a jamais déclaré le sien, ni quand
	 * l'avoir a déjà déclaré le remboursement, comme avant le 2026-12-21. L'encaissement en file, refusé ou abandonné
	 * retient le remboursement jusqu'à son envoi (`OutgoingEventLib::dispatch()`).
	 *
	 * Le montant suit les taux de l'avoir. Un acompte rendu à la résiliation se date du remboursement (CGI, ann. II,
	 * art. 242 nonies P, I, 3°) ; un règlement annulé, sans argent rendu, du jour déclaré à l'origine, comme toute
	 * annulation (`uncashPayments()`).
	 */
	private static function addCashEventByDepositRefund(\payment\Payment $ePayment, Invoicing $eInvoicingCredit, \selling\Invoice $eInvoiceDeposit, bool $afterCommit): void {

		if(
			$eInvoiceDeposit['invoicing']->empty() or
			OutgoingEventLib::isCashRequested($eInvoicingCredit, $ePayment)
		) {
			return;
		}

		$eInvoicingDeposit = InvoicingLib::getById($eInvoiceDeposit['invoicing']);
		$ePaymentDeposit = $eInvoiceDeposit['depositPayment'];

		if(
			$eInvoicingDeposit->acceptCashed() === FALSE or
			OutgoingEventLib::isCashRequested($eInvoicingDeposit, $ePaymentDeposit) === FALSE
		) {
			return;
		}

		$date = \pass\PassLib::isPaymentCanceled($eInvoiceDeposit, $ePayment) ?
			self::getCashedDateByPayment($eInvoicingDeposit, $ePaymentDeposit) :
			NULL;

		// La facture et non sa facture électronique, que la plateforme rend en positif
		$eInvoiceCredit = \selling\InvoiceLib::getById($ePayment['invoice']);
		self::fillItems($eInvoiceCredit);

		$reportedData = self::buildCashedReportedDataByPayment($ePayment, $eInvoiceCredit, $date);

		InvoicingLib::addEvent($eInvoicingDeposit, InvoicingSetting::STATUS_CASHED, ['reported_data' => $reportedData], ePayment: $ePayment, afterCommit: $afterCommit);

	}

	/**
	 * Un acompte dont l'encaissement part après l'envoi de ses avoirs, qui n'avaient alors rien à rembourser : les
	 * remboursements suivent.
	 */
	private static function addCashEventByDeposit(Invoicing $eInvoicingDeposit, bool $afterCommit): void {

		foreach(\selling\InvoiceLib::getCreditNotesByDeposit($eInvoicingDeposit['invoice']) as $eInvoiceCredit) {

			if(
				$eInvoiceCredit['invoicing']->notEmpty() and
				$eInvoiceCredit['depositPayment']->acceptSendToPartner()
			) {
				self::addCashEventByPayment($eInvoiceCredit['depositPayment'], InvoicingLib::getById($eInvoiceCredit['invoicing']), $afterCommit);
			}

		}

	}

	/**
	 * Le paiement reçu s'enregistre toujours : une facture électronique qui n'accepte pas sa déclaration n'arrête pas le
	 * geste. La déclaration ne part qu'au commit de l'appelant, qui peut encore défaire le règlement, et attend en file une
	 * connexion expirée ou injoignable (`InvoicingLib::addEvent()`) : un encaissement est une donnée à déclarer, qui ne se
	 * perd pas (CGI, ann. II, art. 242 nonies P, I).
	 */
	public static function addCashEventByPaymentWithoutFail(\payment\Payment $ePayment, Invoicing $eInvoicing): void {

		if($eInvoicing->acceptCashed() === FALSE) {
			return;
		}

		self::addCashEventByPayment($ePayment, $eInvoicing, afterCommit: TRUE);

	}

	/**
	 * Construit le bloc `reported_data` (MDT-207 MEN) pour l'encaissement d'un règlement (fr:212) :
	 * son montant réparti par taux de TVA depuis la ventilation du document. La norme refuse un
	 * encaissement sans répartition (BR-FR-CDV-14).
	 *
	 * Chaque montant porte le jour où le règlement a été reçu (MDT-219), donnée obligatoire de
	 * l'encaissement (CGI, ann. II, art. 242 nonies P, I, 3°) : sans elle, la plateforme le date du
	 * jour où l'événement lui parvient, qui peut venir bien après.
	 *
	 * @param ?string $date Le jour à déclarer quand ce n'est pas celui du règlement.
	 */
	public static function buildCashedReportedDataByPayment(\payment\Payment $ePayment, \selling\Invoice|Invoicing $e, ?string $date = NULL): array {

		$ePayment->expects(['paidAt']);

		$reportedData = [];

		foreach(self::getAmountsByVat($ePayment, $e) as $vatRate => $amount) {

			$reportedData[] = [
				'currency_code' => 'EUR',
				'amount' => $amount,
				'type_code' => InvoicingSetting::AMOUNT_CASHED,
				'value_percent' => $vatRate,
				'date' => $date ?? $ePayment['paidAt'],
			];

		}

		return $reportedData;

	}

	/**
	 * Le montant d'un règlement à chaque taux du document, au signe du règlement : le remboursement d'un avoir émis se
	 * déclare en négatif, alors que ses totaux sont positifs. Il y part en entier, même au-delà de l'avoir, pour que son
	 * annulation retire tout ce qui a été déclaré.
	 *
	 * Un taux qui ne reçoit rien part à 0 : multiplié par -1, il s'écrirait -0 dans le message.
	 *
	 * @return array<string, float>
	 */
	private static function getAmountsByVat(\payment\Payment $ePayment, \selling\Invoice|Invoicing $e): array {

		$ratios = new \preaccounting\RatioTransactionLib(e: $e, cPayment: new \Collection([$ePayment]), isRefundWhole: TRUE)->filter($ePayment, new \payment\Method());

		return array_map(fn(array $ratioByVat) => $ratios->getPaymentSign($ePayment) * $ratioByVat['splitByPayments'][$ePayment['id']]['amountIncludingVat'] + 0.0, $ratios->getByVat());

	}

	/**
	 * Construit le bloc `reported_data` (MDT-207 MPA) pour un événement fr:211 : montant que
	 * l'acheteur déclare avoir envoyé, réparti par taux de TVA. Contrairement à fr:212 (MEN),
	 * ce montant n'est pas repris dans le calcul du statut de paiement de la facture
	 * (cf. SuperpdpSynchronizerLib::updateInvoicePdpPaymentStatus(), qui ne lit que STATUS_CASHED) —
	 * purement informatif, aucun rapprochement automatique avec le montant encaissé côté vendeur.
	 */
	public static function buildPaymentSentReportedData(\payment\Payment $ePayment, Invoicing $eInvoicing): array {

		$reportedData = [];

		foreach(self::getAmountsByVat($ePayment, $eInvoicing) as $vatRate => $amount) {

			$reportedData[] = [
				'currency_code' => 'EUR',
				'amount' => $amount,
				'type_code' => InvoicingSetting::AMOUNT_PAID,
				'value_percent' => $vatRate,
			];

		}

		return $reportedData;

	}

	/**
	 * Le règlement n'est pas rattaché à l'événement : OutgoingEventLib lui poserait le partnerId de
	 * l'envoi, et Payment::acceptUncashInvoicing() le prendrait alors pour un encaissement à annuler.
	 *
	 * @param bool $afterCommit Le paiement transmis ne part qu'au commit de l'appelant (`InvoicingLib::addEvent()`).
	 */
	public static function addPaymentSentEventByPayment(\payment\Payment $ePayment, Invoicing $eInvoicing, bool $afterCommit = FALSE): void {

		if($eInvoicing->acceptPaymentSent() === FALSE) {
			return;
		}

		$reportedData = self::buildPaymentSentReportedData($ePayment, $eInvoicing);

		InvoicingLib::addEvent($eInvoicing, InvoicingSetting::STATUS_PAYMENT_SENT, ['reported_data' => $reportedData], afterCommit: $afterCommit);

	}

}
