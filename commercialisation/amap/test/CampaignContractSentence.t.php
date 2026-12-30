<?php
namespace amap;

/**
 * La phrase d'écriture d'une campagne aux adhérents d'un contrat compte les adhérents qui recevront
 * l'e-mail, comme celle d'un point de retrait : `CampaignLib::getSubscribers()` compte le titulaire
 * et le second adhérent de chaque souscription, si bien qu'un contrat de deux souscriptions partagées
 * en annonce quatre.
 *
 * Lancement : dev/test package=amap file=CampaignContractSentence
 */
class CampaignContractSentenceTest extends \Test {

	public function testTheSentenceCountsRecipients(): void {

		$eCampaign = new \selling\Campaign([
			'source' => \selling\Campaign::AMAP_CONTRACT,
			'eContract' => new Contract(['id' => 1, 'name' => 'Légumes & fruits'])
		]);

		$sentence = CampaignUi::getSentence($eCampaign, 4);

		$this->assertTrue(str_contains($sentence, 'aux 4 adhérents du contrat <u>'.encode('Légumes & fruits').'</u>'), 'la phrase ne compte pas les adhérents : '.$sentence);

		$sentence = CampaignUi::getSentence($eCampaign, 1);

		$this->assertTrue(str_contains($sentence, 'à l\'adhérent du contrat <u>'.encode('Légumes & fruits').'</u>'), 'témoin : la phrase d\'un seul destinataire ne nomme plus l\'adhérent : '.$sentence);

	}

}
?>
