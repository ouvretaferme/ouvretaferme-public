<?php
namespace mail;

class EmailLib extends EmailCrud {

	public static function getByCustomer(\selling\Customer $eCustomer): \Collection {

		return Email::model()
			->select(Email::getSelection())
			->whereCustomer($eCustomer)
			->whereStatus('NOT IN', [Email::WAITING, Email::SENDING])
			->sort([
				'createdAt' => SORT_DESC
			])
			->getCollection(0, 100);

	}

	public static function getByCampaign(\selling\Campaign $eCampaign): \Collection {

		return Email::model()
			->select(Email::getSelection())
			->whereCampaign($eCampaign)
			->sort([
				'to' => SORT_ASC
			])
			->getCollection();

	}

	/**
	 * Sans borne de structure : une boutique collective pose ses e-mails sous la structure qui la tient, sur la fiche
	 * du client chez le producteur (`ShopObserverLib::newSend()`). Le client borne seul, une fiche n'appartenant qu'à
	 * une structure.
	 */
	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		Email::model()
			->whereCustomer($eCustomerFrom)
			->update(['customer' => $eCustomerTo]);

	}

	public static function clean(): void {

		\mail\Email::model()
			->whereStatus(\mail\Email::SENT)
			->where('sentAt < NOW() - INTERVAL 12 MONTH')
			->delete();

	}

}
?>
