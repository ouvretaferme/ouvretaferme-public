<?php
namespace amap;

/**
 * Un nom qui porte une apostrophe et une esperluette se lit tel quel dans l'objet d'un e-mail et dans
 * sa partie texte, qui ne sont pas du HTML, et encodé une fois dans le corps.
 *
 * Les noms ne sont posés que sur les éléments lus : rien ne s'écrit en base.
 *
 * Lancement : dev/test package=amap file=MailName
 */
class MailNameTest extends SaleCreatedFixtureTest {

	const AMAP = 'L\'AMAP d\'Aulnay & <i>Cie</i>';
	const PRODUCER = 'L\'Épi & <i>Fils</i>';
	const PARTNER = 'Zoé <i>d\'Aulnay</i>';
	const CONTRACT = 'Œufs & <i>volailles</i>';

	public function testTheSubjectNamesTheAmapAndTheProducerAsTheyAreWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $cDistribution] = $this->served();

		$eStructureAmap = $this->getStructure($this->amap);
		$eStructureAmap['name'] = self::AMAP;

		$eStructureProducer = $this->getStructure($this->structureFirst);
		$eStructureProducer['name'] = self::PRODUCER;

		$eDistributionHost = DistributionLib::getById($this->nth($cDistribution, 1)['id']);
		$eDistribution = DistributionLib::getById($eDistribution['id']);

		DistributionLib::fillWithYear(new \Collection([$eDistribution, $eDistributionHost]));

		$eDistributionHolder = new DistributionHolder([
			'distribution' => $eDistribution,
			'producer' => $eProducer,
			'message' => NULL,
			'sales' => 1,
			'orders' => 0,
			'received' => [1 => ['hosted' => TRUE]]
		]);

		$eCustomer = new \selling\Customer([
			'id' => 1,
			'firstName' => 'Noé',
			'status' => \selling\Customer::ACTIVE,
			'eMembershipCurrent' => new Membership(),
			'cSubscriptionRunning' => new \Collection(),
			'cVolunteerUpcoming' => new \Collection()
		]);

		$cSubscriptionDistribution = new \Collection([
			new SubscriptionDistribution(['subscription' => new Subscription(['id' => 1, 'customer' => $eCustomer, 'customerSecond' => new \selling\Customer()])])
		]);

		$eProducerNamed = new Producer(['producer' => $eStructureProducer] + $eProducer->getArrayCopy());

		$eSubscriptionDistributionShared = new SubscriptionDistribution([
			'distribution' => $eDistribution,
			'subscription' => new Subscription([
				'id' => 1,
				'customer' => $eCustomer,
				'customerSecond' => new \selling\Customer(['id' => 2, 'name' => self::PARTNER, 'user' => new \user\User()]),
				'secondPickup' => Subscription::EITHER,
				'secondFrom' => $eDistribution['shopDate']['deliveryDate'],
				'pickupDates' => [],
				'contract' => new Contract(['name' => self::CONTRACT, 'producer' => $eProducerNamed])
			])
		]);

		$mails = [
			'la sortie de l\'AMAP' => [self::AMAP, MailUi::getCustomerRetiredMail($eStructureAmap, $eCustomer)],
			'la livraison annulée' => [self::PRODUCER, MailUi::getDeliveryCanceledMail($eStructureAmap, $eStructureProducer, $eDistributionHolder, TRUE, new \Collection(), $eCustomer)],
			'le panier reporté' => [self::PRODUCER, MailUi::getDeliveryPostponedMail($eStructureAmap, $eStructureProducer, $eDistributionHolder, $eDistributionHost, 'amap', $eCustomer, cSubscriptionDistribution: $cSubscriptionDistribution)],
			'l\'absence posée sur un panier partagé' => [self::PRODUCER, MailUi::getAbsenceSharedMail($eStructureAmap, $eSubscriptionDistributionShared, $eDistributionHost, $eCustomer, SubscriptionDistribution::ABSENT)],
			'l\'absence annulée sur un panier partagé' => [self::PRODUCER, MailUi::getAbsenceSharedMail($eStructureAmap, $eSubscriptionDistributionShared, new Distribution(), $eCustomer, SubscriptionDistribution::KEPT)],
			'le report, au bureau' => [self::PRODUCER, MailUi::getDeliveryPostponedMail($eStructureAmap, $eStructureProducer, $eDistributionHolder, $eDistributionHost, 'producer')],
			'le report, au producteur' => [self::AMAP, MailUi::getDeliveryPostponedProducerMail($eStructureAmap, $eDistributionHolder, $eDistributionHost)],
			'la distribution annulée, au producteur' => [self::AMAP, MailUi::getDistributionCanceledProducerMail($eStructureAmap, $eProducer, $eDistribution, 1, 0)]
		];

		foreach($mails as $case => [$name, [$subject, $text, $html]]) {

			$this->assertTrue(str_contains($subject, $name), $case.' : l\'objet abime le nom, obtenu « '.$subject.' »');
			$this->assertTrue(str_contains($text, $name), $case.' : la partie texte abime le nom, obtenu « '.$text.' »');
			$this->assertTrue(str_contains($html, encode($subject)), $case.' : le titre du corps n\'est pas l\'objet encodé une fois');
			$this->assertFalse(str_contains($html, '<i>'), $case.' : le corps porte une balise venue d\'un nom');

			if(str_contains($case, 'panier partagé')) {
				$this->assertTrue(str_contains($text, self::PARTNER) and str_contains($text, self::CONTRACT), $case.' : la partie texte ne nomme pas l\'autre adhérent et le contrat, obtenu « '.$text.' »');
			}

		}

	}

	public function testTheOfferOfAPlaceNamesTheContractAsItIsWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , , $eContract] = $this->served();

		$eContract = ContractLib::getById($eContract['id'], ['id', 'name', 'producer' => ['amap' => \structure\StructureElement::getSelection(), 'producer' => \structure\StructureElement::getSelection()]]);
		$eContract['name'] = 'Œufs d\'Émile & pain';
		$eContract['producer']['amap']['name'] = self::AMAP;
		$eContract['producer']['producer']['name'] = self::PRODUCER;

		[$subject, $text, $html] = ContractWaitingUi::getOfferMail(new ContractWaiting(['contract' => $eContract, 'offeredUntil' => '2026-06-09']), NULL);

		$this->assertTrue(str_contains($subject, 'Œufs d\'Émile & pain'), 'l\'objet abime le nom du contrat, obtenu « '.$subject.' »');

		foreach(['Œufs d\'Émile & pain', self::PRODUCER, self::AMAP] as $name) {
			$this->assertTrue(str_contains($text, $name), 'la partie texte abime « '.$name.' », obtenu « '.$text.' »');
			$this->assertTrue(str_contains($html, encode($name)), 'le corps n\'encode pas « '.$name.' » une fois');
		}

		$this->assertFalse(str_contains($html, '<i>'), 'le corps porte une balise venue d\'un nom');

	}

}
?>
