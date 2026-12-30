<?php
namespace pass;

// « Partager le lien d'abonnement » : ce que le producteur donne à ses clients pour qu'ils souscrivent l'offre
class OfferShareUi {

	// Le lien de l'offre, jamais l'adresse d'une boutique qui la vend. Suspendu (`Offer::acceptShare()`), il demande ce qui lui
	// manque
	public function share(Offer $eOffer): \Panel {

		if($eOffer['key'] === NULL) {
			$body = $this->getDisabled($eOffer);
		} else if($eOffer->acceptShare()) {

			$url = self::url($eOffer);

			$body = \main\DesignUi::getRows(
				$this->getLink('<a href="'.$url.'" id="pass-offer-link">'.\Lime::getUrl().$url.'</a>', s("Règlement auprès de vous"), 'pass-offer-link').
				$this->getOpen(s("Intégrer sur un site internet"), '/pass/offer:website?id='.$eOffer['id']),
				'flush'
			);
			$body .= $this->getCoordinates(SubscribeUi::getCoordinates($eOffer['structure']), 'mt-2');
			$body .= '<div>'.$this->getDeleteLink($eOffer).'</div>';

		} else {

			$body = \main\DesignUi::getCallout('warning', s("Ce lien est fermé"));

			if($eOffer->hasShareLegal()) {
				$body .= $this->getPhoneForm($eOffer, s("Enregistrer et rouvrir le lien"), 'mt-2');
			} else {
				$body .= '<div class="mt-2">'.\structure\AlertUi::getError('Structure::notLegal', ['structure' => $eOffer['structure'], 'btn' => 'btn-primary']).'</div>';
			}

			$body .= '<div class="mt-1">'.$this->getDeleteLink($eOffer).'</div>';

		}

		return $this->getPanel($eOffer, $body);

	}

	// Le téléphone que le client lira, demandé avant de créer le lien à un producteur qui n'en a pas
	public function askPhone(Offer $eOffer): \Panel {
		return $this->getPanel($eOffer, $this->getPhoneForm($eOffer, s("Enregistrer et créer le lien"), 'mt-0'));
	}

	public function deleteKey(Offer $eOffer): \Panel {

		return new \Panel(
			id: 'panel-pass-offer-delete-key',
			title: s("Désactiver le lien"),
			subTitle: encode($eOffer['name']),
			body: \main\DesignUi::getWeigh(
				'info',
				'link-45deg',
				s("Plus personne ne pourra souscrire par ce lien"),
				NULL,
				[
					['icon' => 'eye', 'text' => s("À l'ouverture du lien, le client lira « {value} »", SubscribeUi::getDeadTitle())],
					['icon' => 'code-slash', 'text' => s("L'offre ne sera plus affichée sur les sites internet où vous avez collé son code.")],
				],
				[s("Les abonnements déjà souscrits ne changent pas."), s("Vous pourrez créer un nouveau lien. Son code sera à recopier, sauf sur un site internet créé avec {siteName}.")],
				NULL,
				'<a data-ajax="/pass/offer:doDeleteKey" post-id="'.$eOffer['id'].'" class="btn btn-primary">'.s("Désactiver le lien").'</a>'
			),
			width: \Panel::SHORT,
			placement: \Panel::CENTER
		);

	}

	/**
	 * « Intégrer le lien d'abonnement sur un site internet » : les codes, ce qu'ils rendent, et les coordonnées que tout
	 * visiteur du site lira derrière « S'abonner ». Le rendu pose le bloc lui-même, sans le script qu'un autre site charge.
	 */
	public function website(Offer $eOffer, \website\Website $eWebsite): string {

		$target = 'otf-abonnement-'.$eOffer['key'];
		$script = \website\WidgetUi::getEmbedScript(\Lime::getUrl().self::url($eOffer).'/embed.js?target='.$target, $target);

		$h = '<div class="util-block mb-3">';

			$h .= \website\WidgetUi::getCodes($eOffer['structure'], $eWebsite, '@abonnement='.$eOffer['id'], $script, copy: TRUE);

			$h .= '<h4>'.s("Rendu").'</h4>';
			$h .= new WidgetUi()->getOffer($eOffer);

			$h .= $this->getCoordinates(SubscribeUi::getCoordinates($eOffer['structure']), 'mt-2');

		$h .= '</div>';

		return $h;

	}

	// `$startAt` : la première livraison à cocher, une de celles que l'offre propose
	public static function url(Offer $eOffer, ?string $startAt = NULL): string {

		$eOffer->expects(['key']);
		return '/s-abonner/'.$eOffer['key'].(($startAt === NULL) ? '' : '?startAt='.$startAt);

	}

	protected function getPanel(Offer $eOffer, string $body): \Panel {

		return new \Panel(
			id: 'panel-pass-offer-share',
			title: s("Partager le lien d'abonnement"),
			subTitle: encode($eOffer['name']),
			body: $body,
			width: \Panel::SHORT,
			placement: \Panel::CENTER
		);

	}

	protected function getLink(string $label, string $detail, string $id): string {

		return \main\DesignUi::getRow('div',
			'<div>'.
				'<div class="util-text-ellipsis"><b>'.$label.'</b></div>'.
				'<div class="util-text-ellipsis util-annotation">'.$detail.'</div>'.
			'</div>'.
			\util\TextUi::copy('#'.$id, s("Lien copié"), s("Copier"), 'btn btn-sm btn-outline-primary')
		);

	}

	// Le rang qui ouvre un écran d'intégration
	protected function getOpen(string $label, string $url): string {
		return \main\DesignUi::getRow('a', '<div>'.$label.'</div>'.\Asset::icon('chevron-right'), attributes: ['href' => $url]);
	}

	protected function getDisabled(Offer $eOffer): string {

		return \main\DesignUi::getRows(\main\DesignUi::getRow('div',
			'<div>'.s("Lien d'abonnement désactivé").'</div>'.
			'<a data-ajax="/pass/offer:doUpdateKey" post-id="'.$eOffer['id'].'" class="btn btn-sm btn-outline-primary">'.s("Créer un nouveau lien").'</a>'
		), 'flush');

	}

	protected function getPhoneForm(Offer $eOffer, string $submit, string $class): string {

		$form = new \util\FormUi();

		$coordinates = SubscribeUi::getCoordinates($eOffer['structure']);
		$coordinates[s("Téléphone")] = '<div data-wrapper="phone">'.$form->dynamicField($eOffer['structure'], 'phone').'</div>';

		$h = $form->openAjax('/pass/offer:doUpdateKey');
			$h .= $form->hidden('id', $eOffer);
			$h .= $this->getCoordinates($coordinates, $class);
			$h .= $form->submit($submit);
		$h .= $form->close();

		return $h;

	}

	protected function getCoordinates(array $coordinates, string $class): string {

		$h = '<h4 class="'.$class.'">'.s("Coordonnées montrées au client").'</h4>';
		$h .= '<dl class="util-presentation util-presentation-1 mb-2">';
			foreach($coordinates as $label => $value) {
				$h .= '<div class="util-presentation-row"><dt>'.$label.'</dt><dd>'.$value.'</dd></div>';
			}
		$h .= '</dl>';

		return $h;

	}

	protected function getDeleteLink(Offer $eOffer): string {
		return '<a href="/pass/offer:deleteKey?id='.$eOffer['id'].'" class="btn btn-outline-primary">'.s("Désactiver le lien").'</a>';
	}

}
?>
