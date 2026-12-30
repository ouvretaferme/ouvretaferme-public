<?php
/**
 * L'ajout d'un financeur depuis le formulaire de l'essai (`FunderUi::getField()`, `TrialFunderForm.add()`), qui ne
 * poste que l'essai et le nom tapé : le reste du formulaire attend son envoi. Le refus du nom se rattache à la ligne
 * d'ajout (`funder-name`) et non au titre de l'essai, qui porte aussi un champ `name`.
 */
new Page()
	->post('doCreate', function($data) {

		$data->eTrial = \trial\TrialLib::getById(POST('id'))->validate('canWritePresentation', 'acceptWrite');

		$data->e = new \trial\Funder(['trial' => $data->eTrial]);

		$fw = new FailWatch();

		$data->e->build(\trial\FunderLib::getPropertiesCreate(), $_POST, new PropertyList()->setWrapper(fn(string $property) => 'funder-'.$property));

		$fw->validate();

		\trial\FunderLib::create($data->e);

		$fw->validate();

		throw new ViewAction($data);

	});
?>
