// La dernière ligne de la table des races ouvre à sa place la ligne de saisie qui la suit, et « Annuler » la referme
// (animal\BreedUi::getEntry()).
document.delegateEventListener('click', '#panel-animal-breed-list [data-animal-breed-add]', function() {

	const entry = this.nextElementSibling;

	this.classList.add('hide');
	entry.classList.remove('hide');

	entry.qs('input:not([type="hidden"])')?.focus();

});

document.delegateEventListener('click', '#panel-animal-breed-list [data-animal-breed-cancel]', function() {

	const entry = this.closest('.util-table-add-entry');

	entry.classList.add('hide');
	entry.previousElementSibling.classList.remove('hide');

});
