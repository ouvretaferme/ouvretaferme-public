<?php
namespace invoicing;

/**
 * Le motif et le statut d'un événement viennent de la plateforme agréée, et un code que le produit ne connaît
 * pas s'affiche tel qu'il est arrivé : il n'atteint l'écran qu'échappé, une seule fois, et un code connu garde
 * son libellé.
 *
 * L'action attendue par l'émetteur du statut, elle, n'a pas de forme lisible sous un code inconnu : la frise dit
 * qu'une action est attendue, et le code se signale une fois. Elle écrivait « 1 », ce que rend `trigger_error()`.
 *
 * Lancement : dev/test package=invoicing file=EventEscape
 */
class EventEscapeTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const PAYLOAD = '<img src=x onerror=alert(1)>';
	const ESCAPED = '&lt;img src=x onerror=alert(1)&gt;';

	public function init(): void {

		parent::init();

		// La phrase d'un statut nomme la structure, que le décor comptable lit sans son nom.
		$this->eStructure['name'] = 'zzTest structure';

		\structure\Structure::setConnected($this->eStructure);

	}

	public function testUnknownReasonIsEscapedInTheHistory(): void {

		$this->assertEscaped($this->getHistory(self::PAYLOAD), 'le motif inconnu');

	}

	public function testKnownReasonKeepsItsApostropheInTheHistory(): void {

		$html = $this->getHistory(EventSetting::REASON_REJ_UNI);

		$this->assertTrue(str_contains(html_entity_decode($html, ENT_QUOTES), 'Contrôle d\'unicité'), 'l\'apostrophe se lit à l\'écran');
		$this->assertFalse(str_contains($html, '&amp;'), 'le libellé n\'est pas échappé deux fois');

	}

	public function testAnUnknownRequestedActionIsNamedAndReported(): void {

		$reported = [];

		set_error_handler(function(int $level, string $message) use(&$reported): bool {
			$reported[] = $message;
			return TRUE;
		});

		try {
			$unknown = $this->getRequestedAction('CODEINCONNU');
			$this->getRequestedAction('CODEINCONNU');
			$known = $this->getRequestedAction(EventSetting::REQUESTED_ACTION_REFUND);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals('Une action est attendue de votre part', $unknown, 'un code inconnu dit qu\'une action est attendue');
		$this->assertEquals('Votre client attend le remboursement du paiement de la facture', $known, 'témoin : un code connu garde son libellé');
		$this->assertEquals(1, count($reported), 'le code inconnu se signale une seule fois : '.implode(', ', $reported));
		$this->assertTrue(str_contains($reported[0] ?? '', 'CODEINCONNU'), 'et le signalement le nomme');

	}

	/** Le dernier texte de l'étape, sous le motif : l'action que l'émetteur du statut attend. */
	private function getRequestedAction(string $requestedActionCode): string {

		$html = $this->getHistory(EventSetting::REASON_TOTAL_AMOUNT, ['afnorReasons' => [['reasonCode' => EventSetting::REASON_TOTAL_AMOUNT, 'requestedActionCode' => $requestedActionCode, 'sequence' => 1]]]);

		preg_match_all('/<div class="util-annotation">(.*?)<\/div>/s', $html, $matches);

		return html_entity_decode((string)array_last($matches[1]), ENT_QUOTES);

	}

	public function testUnknownStatusIsEscapedInItsShortForm(): void {

		$this->assertEquals(self::ESCAPED, new EventUi()->getShortStatusText(self::PAYLOAD), 'le libellé court');
		$this->assertEquals(self::ESCAPED, new EventUi()->getStatusText(self::PAYLOAD, $this->buildInvoicing(), [], short: TRUE), 'le mode court de la phrase');

		$this->assertEquals('En litige', new EventUi()->getShortStatusText(InvoicingSetting::STATUS_DISPUTE), 'un statut connu garde son libellé');

	}

	public function testUnknownStatusIsEscapedInTheBadge(): void {

		$this->assertEscaped(InvoicingUi::getPlatformStatus($this->buildInvoicing(['pdpStatus' => self::PAYLOAD])), 'le badge de la facture');

	}

	public function testUnknownStatusIsEscapedInTheAbandonedWarning(): void {

		$eInvoicing = $this->buildInvoicing([
			'cOutgoingEventAbandoned' => new \Collection([
				new OutgoingEvent(['statusCode' => self::PAYLOAD, 'lastError' => NULL]),
			]),
		]);

		$this->assertEscaped(new EventUi()->getAbandonedWarning($eInvoicing), 'l\'alerte d\'un statut abandonné');

	}

	/** Le repli de l'étape reconnaît un statut inconnu à son code, échappé compris. */
	public function testUnknownStatusIsNamedInTheSteps(): void {

		[$label] = new EventUi()->getStatusDetails(self::PAYLOAD, $this->buildInvoicing(), []);
		$this->assertEquals('Statut '.self::ESCAPED, $label, 'un statut à balise');

		[$label] = new EventUi()->getStatusDetails('fr:999', $this->buildInvoicing(), []);
		$this->assertEquals('Statut fr:999', $label, 'un statut sans rien à échapper');

	}

	private function assertEscaped(string $html, string $case): void {

		$this->assertFalse(str_contains($html, self::PAYLOAD), $case.' n\'atteint jamais l\'écran tel quel');
		$this->assertTrue(str_contains($html, self::ESCAPED), $case.' y est échappé, une seule fois');

	}

	private function getHistory(string $reason, array $details = []): string {

		$eEvent = new Event([
			'id' => 1,
			'statusCode' => InvoicingSetting::STATUS_REJECTED_BY_PLATFORM,
			'details' => $details,
			'reason' => $reason,
			'attachmentHash' => NULL,
			'createdAt' => '2026-12-01 10:00:00',
			'user' => new \user\User(),
		]);

		return new EventUi()->getHistory($this->buildInvoicing(), new \Collection([$eEvent]), []);

	}

	private function buildInvoicing(array $values = []): Invoicing {

		return new Invoicing($values + [
			'id' => 1,
			'direction' => Invoicing::IN,
			'type' => 380,
			'priceIncludingVat' => 120.0,
			'amountDueForPayment' => 120.0,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
		]);

	}

}
?>
