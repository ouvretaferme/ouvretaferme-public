<?php
// Invitation d'un producteur sur une boutique collective
new \structure\InvitePage(function($data) {

		\structure\StructureLib::connectByIds(\shop\Shop::model(), [REQUEST('shop')]);

		$data->eShop = \shop\ShopLib::getById(REQUEST('shop'), \shop\Shop::getSelection() + ['structure' => \structure\Structure::getSelection()])->validate('canWrite', 'acceptWrite', 'acceptInviteProducer');

	})
	->getCreateElement(function($data) {

		return new \structure\Invite([
			'structure' => $data->eShop['structure'],
			'type' => \structure\Invite::PRODUCER,
			'eShop' => $data->eShop
		]);

	})
	->create(fn($data) => throw new ViewAction($data))
	->doCreate(function($data) {

		// Sans adresse, aucun e-mail ne part.
		throw new RedirectAction(\shop\ShopUi::producersUrl($data->eShop['structure'], $data->eShop).'&success='.(($data->e['email'] === NULL) ? 'structure\\Invite::createdLink' : 'structure\\Invite::created'));

	});
?>
