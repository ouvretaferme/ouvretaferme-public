<?php
new AdaptativeView('createCollection', function($data, PanelTemplate $t) {
	return new \mail\ContactUi()->createCollection($data->eStructure);
});

new JsonView('export', function($data, AjaxTemplate $t) {
	$t->qs('#contact-export')->innerHtml(new \mail\ContactUi()->getExport($data->eStructure, $data->cContact, $data->search));
	$t->qs('#contact-export-link')->hide();
});

new AdaptativeView('/optIn/{structure}/{checksum}', function($data, BaseTemplate $t) {

	$form = new \util\FormUi();

	$t->title = $data->isUnsubscribe ?
		s("Ne plus recevoir ces e-mails") :
		s("Recevoir les communications par e-mail d'un producteur");
	$t->header = '<h1 id="contact-optin-title" class="text-center">'.$t->title.'</h1>';

	if($data->isUnsubscribe) {

		$h = $form->openAjax('/mail/contact:doUpdateOptInByEmail', ['id' => 'contact-optin', 'class' => 'util-page-public text-center']);
			$h .= $form->hidden('id', $data->eStructure['id']);
			$h .= $form->hidden('checksum', $data->checksum);
			$h .= $form->hidden('input', $data->input);
			$h .= $form->hidden('consent', 0);
			$h .= '<h3>'.\structure\StructureUi::getRealLogo($data->eStructure, '3rem').'  '.encode($data->eStructure['name']).'</h3>';
			$h .= '<p>'.s("Seule l'adresse qui a reçu l'e-mail sera désinscrite.").'</p>';
			$h .= $form->submit(s("Me désinscrire"));
		$h .= $form->close();

		echo $h;

		return;

	}

	$h = $form->openAjax('/mail/contact:doUpdateOptInByEmail', ['id' => 'contact-optin']);
		$h .= $form->hidden('id', $data->eStructure['id']);
		$h .= $form->hidden('checksum', $data->checksum);
		$h .= $form->group(
			s("Producteur"),
			\structure\StructureUi::getRealLogo($data->eStructure, '3rem').'  '.encode($data->eStructure['name'])
		);
		$h .= '<div style="width: 3rem; position: absolute; right: 5rem; top: 2rem;">';
			$h .= \Asset::svg('main','friends/poule.svg');
		$h .= '</div>';
		if($data->input !== NULL) {
			$h .= $form->hidden('input', $data->input);
			$h .= $form->hidden('key', $data->key);
			$h .= $form->group(
				s("Votre adresse e-mail"),
				encode($data->email)
			);
		} else {
			$h .= $form->group(
				s("Votre adresse e-mail"),
				$form->text('email')
			);
		}
		$h .= $form->group(
			s("Recevoir les communications"),
			$form->yesNo('consent', $data->consent, [
				'yes' => s("Oui, les recevoir"),
				'no' => s("Ne rien recevoir")
			])
		);
		$h .= $form->group(
			content: $form->submit(s("Enregistrer"))
		);
	$h .= $form->close();

	echo $h;

});

new AdaptativeView('doUpdateOptInByEmail', function($data, AjaxTemplate $t) {

	$h = '<div>';
		$h .= '<div class="text-center">';
			if($data->consent and $data->isProven) {
				$title = s("Votre abonnement a bien été enregistré !");
				$h .= '<h3>'.s("{structure} vous enverra désormais ses communications par e-mail.", ['structure' => encode($data->eStructure['name'])]).'</h3>';
			} else if($data->consent) {
				// Le même texte que l'adresse ait refusé ou non, pour ne pas apprendre qui s'est désabonné
				$title = s("Votre demande est enregistrée");
				$h .= '<h3>'.s("{structure} vous enverra ses communications par e-mail, sauf si vous vous en êtes déjà désabonné.", ['structure' => encode($data->eStructure['name'])]).'</h3>';
				$h .= '<p>'.s("Dans ce cas, réabonnez-vous depuis <link>les préférences de votre compte</link>.", ['link' => '<a href="/mail/contact:updateOptIn">']).'</p>';
			} else {
				$title = s("Votre désabonnement a bien été enregistré !");
				$h .= '<h3>'.s("{structure} ne vous enverra plus de communication par e-mail.", ['structure' => encode($data->eStructure['name'])]).'</h3>';
			}
			$h .= '<br/><br/>';
		$h .= '</div>';
		$h .= \Asset::image('main', 'producers.webp', ['style' => 'width: 50rem; display: block; margin: auto;']);
	$h .= '</div>';

	$t->qs('#contact-optin-title')->innerHtml($title);
	$t->qs('#contact-optin')->outerHtml($h);

});

new AdaptativeView('get', function($data, PanelTemplate $t) {
	return new \mail\ContactUi()->getPanel(\structure\Structure::getConnected(), $data->e);
});

new JsonView('doUpdateActive', function($data, AjaxTemplate $t) {

	// L'interrupteur est à la fois dans le tableau, que le téléphone masque, et dans la fiche ouverte par-dessus
	$t->qsa('[data-reference="contact-active-switch-'.$data->e['id'].'"]')->toggleSwitch('post-active', [TRUE, FALSE]);

	// La carte de la liste, au téléphone. Une cellule se remplit et ne se remplace pas : un `<td>` analysé hors de sa table
	// se perdrait.
	$t->qs('#contact-state-'.$data->e['id'])->innerHtml(\mail\ContactUi::getState(\structure\Structure::getConnected(), $data->e));
	$t->qs('#contact-'.$data->e['id'].' > .util-list-swipe')->innerHtml(new \mail\ContactUi()->getSwipe($data->e));

});

new JsonView('doUpdateNewsletter', function($data, AjaxTemplate $t) {
	$t->qsa('[data-reference="contact-newsletter-switch-'.$data->e['id'].'"]')->toggleSwitch('post-newsletter', [TRUE, FALSE]);
	$t->qs('#contact-details-'.$data->e['id'])->innerHtml(new \mail\ContactUi()->getDetails($data->e));
});

new AdaptativeView('updateOptIn', function($data, PanelTemplate $t) {
	return new \mail\ContactUi()->updateOptIn($data->cContact);
});

new JsonView('query', function($data, AjaxTemplate $t) {

	$results = $data->cContact->makeArray(fn($eContact) => \mail\ContactUi::getAutocomplete($eContact));

	if($data->hasNew) {
		$results[] = \mail\ContactUi::getAutocompleteCreate($data->eStructure);
	}

	$t->push('results', $results);

});

new AdaptativeView('doNewsletter', function($data, AjaxTemplate $t) {

	$t->qs('#newsletter-form')->outerHtml('<div class="util-block-success util-flash">'.\mail\AlertUi::getSuccess('Contact::createdNewsletter').'</div>');

});
?>
