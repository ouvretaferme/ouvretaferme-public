<?php
namespace invoicing;

/**
 * Un événement de facture se lit en français dans l'historique : la plateforme agréée envoie son motif sous
 * forme de code et sa note en anglais, et ni l'un ni l'autre n'atteint l'écran tel quel quand le produit les
 * connait.
 *
 * Sans base : la facture et ses événements sont construits en mémoire, et la structure connectée ne porte
 * que son nom. Les statuts sont tenus par `StatusRole`, la traduction des notes par `EventNote` et
 * `NoteTranslation`, et un motif que le produit ne connait pas par `EventEscape`.
 *
 * Lancement : dev/test package=invoicing file=EventReasonSanity
 */
class EventReasonSanityTest extends \Test {

	public function init(): void {

		// Un identifiant qu'aucune structure ne porte : la phrase d'un statut ne lit que son nom
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'name' => 'zzTest structure']));

	}

	/**
	 * Par réflexion et non par une liste recopiée : un motif ajouté au produit entre dans le test, et doit avoir
	 * son libellé.
	 */
	public function testEveryReasonIsReadableInTheHistory(): void {

		$reasons = array_filter(new \ReflectionClass(EventSetting::class)->getConstants(), fn(string $name) => str_starts_with($name, 'REASON_'), ARRAY_FILTER_USE_KEY);

		$this->assertTrue(in_array(EventSetting::REASON_REJ_ADR, $reasons, TRUE), 'les motifs du produit sont lus, celui d\'un rejet de la plateforme compris');

		$withoutLabel = [];
		$missing = [];

		foreach($reasons as $name => $reason) {

			$label = new EventUi()->reasonText($reason);
			$html = $this->getHistory(['reason' => $reason]);

			if(in_array($label, ['', $reason], TRUE)) {
				$withoutLabel[] = $name;
			} else if(str_contains($html, encode($label)) === FALSE or str_contains($html, $reason)) {
				$missing[] = $name;
			}

		}

		$this->assertEquals([], $withoutLabel, 'motif sans libellé, qui s\'affiche par son code (ajouter sa ligne dans EventUi::reasonText())');
		$this->assertEquals([], $missing, 'motif dont l\'historique n\'écrit pas le libellé, ou laisse voir le code');

		$this->assertTrue(str_contains(html_entity_decode($this->getHistory(['reason' => EventSetting::REASON_REJ_ADR]), ENT_QUOTES), 'Contrôle d\'adressage'), 'le rejet d\'adressage se lit en toutes lettres');

	}

	/** L'historique écrit la note traduite, avec sa date, et non la phrase en anglais que la plateforme envoie. */
	public function testTheActivationDateOfAnAddressIsReadableInTheHistory(): void {

		$html = $this->getHistory([
			'details' => [['notes' => [['contents' => [['content' => 'Routing address validity period has not started yet (valid_from: 2026-09-01)']]]]]],
			'reason' => NULL,
		]);

		$this->assertTrue(str_contains($html, 'activation le 01/09/2026'), 'la date est écrite en français');
		$this->assertFalse(str_contains($html, 'Routing address'), 'et la phrase d\'origine a disparu');

	}

	private function getHistory(array $values): string {

		$eInvoicing = new Invoicing([
			'id' => 1,
			'direction' => Invoicing::OUT,
			'type' => 380,
			'priceIncludingVat' => 120.0,
			'amountDueForPayment' => 120.0,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
		]);

		$eEvent = new Event($values + [
			'id' => 1,
			'statusCode' => InvoicingSetting::STATUS_REJECTED_BY_PLATFORM,
			'details' => [],
			'attachmentHash' => NULL,
			'createdAt' => '2026-12-01 10:00:00',
			'user' => new \user\User(),
		]);

		return new EventUi()->getHistory($eInvoicing, new \Collection([$eEvent]), []);

	}

}
?>
