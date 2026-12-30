<?php
namespace invoicing;

/**
 * La rangée « Facture électronique » montre le dernier statut, et le suivi qu'elle déplie ne le répète pas : l'étape
 * atteinte au même statut et du même jour s'efface, et ce qu'elle dit de plus que la rangée passe dessous
 * (`InvoicingUi::getStatusItem()`). Un rejet au motif « DOUBLON » d'une facture émise, sans première occurrence
 * connue, se dit en une phrase qui reprend le numéro de la facture, à la place de la note et du motif.
 *
 * Le suivi déplié va du plus récent au plus ancien, les étapes à venir au-dessus : le règlement partiel d'un avoir se
 * lisait en tête, puis se répétait en bas, sous le dépôt et la mise à disposition (signalé le 23/12/2026). Un règlement
 * partiel ou un trop-perçu s'écrit une fois, sur la rangée, avec sa pastille d'alerte et son montant.
 *
 * Sans base : la facture est construite à la main, et son suivi aussi, ou tiré de ses événements par
 * `InvoicingLib::getStatusSteps()`.
 * Lancement : dev/test package=invoicing file=RowStep
 */
class RowStepTest extends \Test {

	const NUMBER = 'FA-TEST-RANGEE';

	public function setUp(): void {

		parent::setUp();

		// Un identifiant qu'aucune structure ne porte : seul son nom est lu, pour nommer la structure qui agit
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'name' => 'Structure de test']));

	}

	public function testDuplicateWithoutFirstIsOneSentence(): void {

		$details = [['notes' => [['subject' => 'AAO', 'contents' => [['content' => 'invoice '.self::NUMBER.' already received']], 'content_code' => '']], 'reason' => EventSetting::REASON_DUPLICATE]];

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-09-02 17:28:26', [
			$this->getStep(InvoicingSetting::STATUS_SENT, '2026-09-01 06:47:25'),
			$this->getStep(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-09-02 17:28:26', $details, EventSetting::REASON_DUPLICATE),
		], duplicateReason: TRUE);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertTrue(str_contains($h, "La plateforme a déjà reçu une facture portant le numéro ".self::NUMBER."."), 'phrase du doublon absente');
		$this->assertEquals(1, $this->countBadges($h, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM), 'le rejet s\'écrit une fois');
		[, , $note] = new EventUi()->getStatusDetails(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, $eInvoicing, $details, summary: TRUE);
		$this->assertTrue($note !== '', 'la plateforme a écrit une note');
		// La note traduite ouvre la phrase : elle ne s'écrit qu'une fois, dans la phrase
		$this->assertEquals(1, substr_count($h, substr($note, 2, -1)), 'la note de la plateforme s\'affiche à côté de la phrase');
		$this->assertFalse(str_contains($h, encode(new EventUi()->reasonText(EventSetting::REASON_DUPLICATE))), 'le motif brut s\'affiche à côté de la phrase');
		$this->assertFalse(str_contains($h, 'facturation-electronique-logo'), 'le logo répète l\'intitulé de la rangée');

	}

	/**
	 * Une facture reçue rejetée : la plateforme écrit la même note sous deux sujets (AAO et AA0), relevé sur une facture
	 * de la dev le 17/12/2026, puis une règle de validation. La rangée écrit chaque note une fois, et la phrase de la
	 * première ne se colle pas à la suivante par « ., ».
	 */
	public function testReceivedRejectedNoteOnce(): void {

		$note = fn(string $subject, string $content) => ['subject' => $subject, 'contents' => [['content' => $content]], 'content_code' => ''];
		$xmp = 'invalid file: missing ConformanceLevel in XMP';

		$details = [['notes' => [$note('AAO', $xmp), $note('AA0', $xmp), $note('AAO', '[BR-CO-14]-Invoice total VAT amount')], 'reason' => EventSetting::REASON_REJ_SEMAN]];

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-11-10 09:45:42', [
			$this->getStep(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-11-10 09:45:42', $details, EventSetting::REASON_REJ_SEMAN),
		], direction: Invoicing::IN);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		// La note seule, traduite comme la rangée la traduit
		[, , $alone] = new EventUi()->getStatusDetails(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, $eInvoicing, [['notes' => [$note('AAO', $xmp)]]], summary: TRUE);
		$this->assertTrue($alone !== '', 'la note de la plateforme n\'est pas traduite');

		$this->assertEquals(1, substr_count($h, substr($alone, 2, -1)), 'la note répétée par la plateforme s\'écrit plusieurs fois');
		$this->assertFalse(str_contains($h, '.,'), 'une phrase se colle à la suivante par « ., »');

	}

	/** Deux règlements reçus du même montant dans un même encaissement restent deux montants : seule une note répétée s'écrit une fois. */
	public function testEqualAmountsStay(): void {

		$amount = ['type_code' => InvoicingSetting::AMOUNT_CASHED, 'net_amount' => 386.16];
		$details = [['amounts' => [$amount, $amount]]];

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_CASHED, '2026-11-10 09:00:00', [
			$this->getStep(InvoicingSetting::STATUS_CASHED, '2026-11-10 09:00:00', $details),
		]);

		// Le résumé ne montre les montants d'un encaissement que s'il est le seul de la facture
		$eInvoicing['cEvent'] = new \Collection([new Event(['statusCode' => InvoicingSetting::STATUS_CASHED])]);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertEquals(2, substr_count($h, \util\TextUi::money(386.16, precision: 2)), 'deux montants égaux s\'écrivent une seule fois');

	}

	/** Un refus au motif « DOUBLON » vient du client, qui a reçu l'autre facture (XP Z12-014 annexe A V1.5, § 3.2.1.4). */
	public function testRefusedDuplicateNamesCustomer(): void {

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_REFUSED, '2026-09-02 17:28:26', [
			$this->getStep(InvoicingSetting::STATUS_SENT, '2026-09-01 06:47:25'),
			$this->getStep(InvoicingSetting::STATUS_REFUSED, '2026-09-02 17:28:26', [['reason' => EventSetting::REASON_DUPLICATE]], EventSetting::REASON_DUPLICATE),
		], duplicateReason: TRUE);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertTrue(str_contains($h, "Le client a déjà reçu une facture portant le numéro ".self::NUMBER.", mais elle n'est pas sur Ouvretaferme."), 'le refus ne dit pas que le client a reçu l\'autre facture');
		$this->assertFalse(str_contains($h, "La plateforme a déjà reçu"), 'le refus attribue l\'autre facture à la plateforme');
		$this->assertEquals(1, $this->countBadges($h, InvoicingSetting::STATUS_REFUSED), 'le refus s\'écrit une fois');

	}

	/** La mise à disposition reste sur la rangée, les étapes à venir dans le suivi. */
	public function testRowStatusLeavesSteps(): void {

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25', [
			$this->getStep(InvoicingSetting::STATUS_RECEIVED, '2026-11-06 03:58:25'),
			$this->getStep(InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25'),
			$this->getStep(InvoicingSetting::STATUS_CASHED, NULL),
		]);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertEquals(1, $this->countBadges($h, InvoicingSetting::STATUS_AVAILABLE), 'la mise à disposition s\'écrit une fois');
		$this->assertEquals(1, $this->countBadges($h, InvoicingSetting::STATUS_RECEIVED), 'l\'étape précédente reste');
		$this->assertTrue(str_contains($h, s("à venir")), 'l\'étape à venir reste');

	}

	/** Une étape au même statut un autre jour n'est pas celle de la rangée : elle reste dans le suivi. */
	public function testOtherDayStays(): void {

		$eInvoicing = $this->getInvoicing(InvoicingSetting::STATUS_AVAILABLE, '2026-11-08 10:00:00', [
			$this->getStep(InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25'),
		]);

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertEquals(2, $this->countBadges($h, InvoicingSetting::STATUS_AVAILABLE), 'l\'étape d\'un autre jour disparaît');

	}

	/** Le règlement partiel d'un avoir s'écrit une fois, sur la rangée : pastille d'alerte, auteur et montant. Le suivi remonte le temps. */
	public function testPartialPaymentIsTheRow(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-08 10:20:00'],
			[InvoicingSetting::STATUS_RECEIVED, '2026-12-08 10:21:00'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-12-08 10:24:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-12-15 16:40:00', $this->getCashedDetails('2026-12-15', '-100.00')],
		], Invoicing::PARTIAL_PAID);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['15/12', 'warning', 'Règlement reçu'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals(['Par Structure de test', '-100,00 €'], $row['annotations']);
		$this->assertEquals([
			['08/12', 'info', 'Mise à disposition'],
			['08/12', 'info', 'Reçue'],
			['08/12', 'info', 'Déposée'],
		], $steps);

	}

	/** Un trop-perçu suit la même règle que le règlement partiel. */
	public function testOverpaidIsTheRow(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-04 10:20:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-12-14 16:40:00', $this->getCashedDetails('2026-12-14', '200.00')],
		], Invoicing::OVERPAID);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['14/12', 'warning', 'Règlement reçu'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals(['Par Structure de test', '200,00 €'], $row['annotations']);
		$this->assertEquals([['04/12', 'info', 'Déposée']], $steps);

	}

	/** Le règlement entier ne prend pas la pastille d'alerte. */
	public function testFullPaymentHasNoWarning(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-09 10:20:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-12-16 16:40:00', $this->getCashedDetails('2026-12-16', '160.00')],
		], Invoicing::PAID);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['16/12', 'info', 'Règlement reçu'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals(['Par Structure de test', '160,00 €'], $row['annotations']);
		$this->assertEquals([['09/12', 'info', 'Déposée']], $steps);

	}

	/** Les étapes à venir passent au-dessus des étapes atteintes, la plus lointaine en tête. */
	public function testUpcomingStepsComeFirst(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_API_UPLOADED, '2026-12-09 10:19:00'],
			[InvoicingSetting::STATUS_SENT, '2026-12-09 10:20:00'],
		], NULL);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['09/12', 'info', 'Déposée'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals([
			['à venir', 'neutral', 'Règlement reçu'],
			['à venir', 'neutral', 'Reçue'],
		], $steps);

		// Le statut de la rangée est hors du suivi : l'étape atteinte passe sous celles à venir
		$eInvoicing['pdpStatus'] = InvoicingSetting::STATUS_API_UPLOADED;

		$this->assertEquals([
			['à venir', 'neutral', 'Règlement reçu'],
			['à venir', 'neutral', 'Reçue'],
			['09/12', 'info', 'Déposée'],
		], $this->read($eInvoicing)[1]);

	}

	/** L'année compte dans l'ordre, que l'écran n'écrit pas. */
	public function testOrderCrossesTheYear(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-30 10:20:00'],
			[InvoicingSetting::STATUS_AVAILABLE, '2027-01-02 10:24:00'],
			[InvoicingSetting::STATUS_CASHED, '2027-01-05 16:40:00', $this->getCashedDetails('2027-01-05', '160.00')],
		], Invoicing::PAID);

		$this->assertEquals([
			['02/01', 'info', 'Mise à disposition'],
			['30/12', 'info', 'Déposée'],
		], $this->read($eInvoicing)[1]);

	}

	/** Un encaissement d'un autre jour que le statut de la rangée reste dans le suivi, avec son alerte et son montant. */
	public function testCashedOnAnotherDayStays(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-08 10:20:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-12-15 16:40:00', $this->getCashedDetails('2026-12-15', '-100.00')],
		], Invoicing::PARTIAL_PAID);
		$eInvoicing['pdpStatusAt'] = '2026-12-17 09:00:00';

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		$this->assertEquals([
			['15/12', 'warning', 'Règlement reçu'],
			['08/12', 'info', 'Déposée'],
		], $this->read($eInvoicing)[1]);
		$this->assertTrue(str_contains($this->toText($h), 'Structure de test (-100,00 €)'), 'le montant de l\'étape disparaît');

	}

	/** Un encaissement suivi d'un autre statut reste dans le suivi, avec son alerte. */
	public function testCashedUnderAnotherStatusStays(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-12-08 10:20:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-12-15 16:40:00', $this->getCashedDetails('2026-12-15', '50.00')],
			[InvoicingSetting::STATUS_DISPUTE, '2026-12-15 18:00:00'],
		], Invoicing::PARTIAL_PAID);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['15/12', 'warning', 'En litige'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals([
			['15/12', 'warning', 'Règlement reçu'],
			['08/12', 'info', 'Déposée'],
		], $steps);

	}

	/** Le rejet pour doublon reste sur la rangée, et ses étapes remontent le temps. */
	public function testDuplicateRejectionOrder(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-09-01 06:47:25'],
			[InvoicingSetting::STATUS_SENT_BY_PLATFORM, '2026-09-01 06:48:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-09-02 09:00:00', $this->getCashedDetails('2026-09-02', '160.00')],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-09-03 17:28:26', [], EventSetting::REASON_DUPLICATE],
		], Invoicing::PAID, duplicateReason: TRUE);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['03/09', 'danger', 'Rejetée'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals([
			['02/09', 'info', 'Règlement reçu'],
			['01/09', 'info', 'Déposée'],
		], $steps);

	}

	/** Une facture reçue remonte aussi le temps, étapes facultatives comprises. */
	public function testReceivedInvoiceOrder(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::IN, [
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-01 09:00:00'],
			[InvoicingSetting::STATUS_DISPUTE, '2026-10-02 09:00:00'],
			[InvoicingSetting::STATUS_COMPLETED, '2026-10-04 09:00:00'],
			[InvoicingSetting::STATUS_APPROVED, '2026-10-05 09:00:00'],
		], NULL);

		[$row, $steps] = $this->read($eInvoicing);

		$this->assertEquals(['05/10', 'info', 'Approuvée'], [$row['date'], $row['badge'], $row['label']]);
		$this->assertEquals([
			['à venir', 'neutral', 'Règlement reçu'],
			['04/10', 'info', 'Complétée'],
			['02/10', 'warning', 'En litige'],
			['01/10', 'info', 'Reçue'],
		], $steps);

	}

	/** Une facture arrivée déjà réglée : son règlement, antérieur au dépôt, passe à sa date et non en tête. */
	public function testPrepaidCashedTakesItsDate(): void {

		$eInvoicing = $this->getInvoicingFromEvents(Invoicing::IN, [
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-05 09:00:00'],
			[InvoicingSetting::STATUS_APPROVED, '2026-10-07 09:00:00'],
		], NULL);
		$eInvoicing['amountDueForPayment'] = 0.0;
		$eInvoicing['pdpPaidAt'] = '2026-10-02';
		$eInvoicing['statusSteps'] = InvoicingLib::getStatusSteps($eInvoicing);

		$this->assertTrue($eInvoicing->isPrepaid(), 'la facture arrive réglée');
		$this->assertEquals([
			['05/10', 'info', 'Reçue'],
			['02/10', 'info', 'Règlement reçu'],
		], $this->read($eInvoicing)[1]);

	}

	/**
	 * Ce que l'écran montre : la rangée, sa date, sa pastille et ses précisions, puis les étapes dépliées, de haut en bas.
	 *
	 * @return array{0: array{date: string, badge: string, label: string, annotations: list<string>}, 1: list<array{0: string, 1: string, 2: string}>}
	 */
	private function read(Invoicing $eInvoicing): array {

		$h = new InvoicingUi()->getStatusItem($eInvoicing, InvoicingUi::getPlatformStatus($eInvoicing));

		[$row, $steps] = explode('<div class="util-fold-content', $h, 2) + [1 => ''];

		$read = function(string $h): array {

			preg_match_all('/invoicing-steps-date">([^<]*)<\/div>.*?<span class="badge ([^"]*)">([^<]*)<\/span>/s', $h, $matches, PREG_SET_ORDER);

			return array_map(fn(array $match) => [$match[1], preg_replace('/^.*badge-(neutral|info|warning|danger).*$/', '$1', $match[2]), $match[3]], $matches);

		};

		[[$date, $badge, $label]] = $read($row);

		preg_match_all('/<(span|div) class="util-annotation">(.*?)<\/\1>/s', $row, $matches);

		return [
			['date' => $date, 'badge' => $badge, 'label' => $label, 'annotations' => array_map($this->toText(...), $matches[2])],
			$read($steps),
		];

	}

	/** Le texte lu, l'espace insécable des montants compris. */
	private function toText(string $h): string {
		return trim(preg_replace('/[\x{00A0}\x{202F}]/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES)));
	}

	/** Un encaissement tel que la plateforme le rend. */
	private function getCashedDetails(string $date, string $amount): array {
		return [['reported_data' => [['date' => $date, 'amount' => $amount, 'type_code' => InvoicingSetting::AMOUNT_CASHED, 'currency_code' => 'EUR', 'value_percent' => '5.50']]]];
	}

	/**
	 * Une facture dont le suivi vient de ses événements, comme les pages le tirent. Son dernier statut est le dernier de `$events`.
	 *
	 * @param list<array{0: string, 1: string, 2?: array, 3?: string}> $events Le statut, la date, les détails et le motif de chaque événement, du plus ancien au plus récent
	 */
	private function getInvoicingFromEvents(string $direction, array $events, ?string $pdpPaymentStatus, bool $duplicateReason = FALSE): Invoicing {

		$cEvent = new \Collection();

		foreach(array_reverse($events, preserve_keys: TRUE) as $position => $event) {
			$cEvent[] = new Event(['partnerId' => $position + 1, 'statusCode' => $event[0], 'createdAt' => $event[1], 'details' => $event[2] ?? [], 'reason' => $event[3] ?? NULL]);
		}

		$eInvoicing = $this->getInvoicing(array_last($events)[0], array_last($events)[1], [], $duplicateReason, $direction);

		$eInvoicing->merge([
			'id' => NULL,
			// Sans numéro, la facture est seule à le porter (`InvoicingLib::isNumberFirst()`)
			'number' => NULL,
			'processingRule' => NULL,
			'cEvent' => $cEvent,
			'pdpPaymentStatus' => $pdpPaymentStatus,
			'pdpPaidAt' => NULL,
			'date' => '2026-09-01',
		]);

		$eInvoicing['statusSteps'] = InvoicingLib::getStatusSteps($eInvoicing);
		$eInvoicing['number'] = self::NUMBER;

		return $eInvoicing;

	}

	private function countBadges(string $h, string $status): int {
		return substr_count($h, 'badge-dot">'.new EventUi()->getShortStatusText($status).'</span>');
	}

	private function getStep(string $status, ?string $date, array $details = [], ?string $reason = NULL): array {

		return [
			'status' => $status,
			'details' => $details,
			'reason' => $reason,
			'date' => $date,
			'sortAt' => $date,
			'class' => ($date === NULL) ? '' : 'done',
		];

	}

	private function getInvoicing(string $pdpStatus, string $pdpStatusAt, array $steps, bool $duplicateReason = FALSE, string $direction = Invoicing::OUT): Invoicing {

		return new Invoicing([
			'direction' => $direction,
			'type' => NULL,
			'number' => self::NUMBER,
			'priceIncludingVat' => 100.0,
			'amountDueForPayment' => 100.0,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
			'pdpStatus' => $pdpStatus,
			'pdpStatusAt' => $pdpStatusAt,
			'cEvent' => new \Collection(),
			'statusSteps' => $steps,
			'duplicate?' => fn() => ['reason' => $duplicateReason, 'eInvoicingFirst' => new Invoicing()],
		]);

	}

}
