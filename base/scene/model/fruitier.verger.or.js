// L'arbre de fruitier.verger.js, chargé de fruits dorés.
import { build as buildTree } from './fruitier.verger.js';

export { GRAINES } from './fruitier.verger.js';

export function build(THREE, helpers, { graine = 1 } = {}) {
	return buildTree(THREE, helpers, { fruit: 'or', graine });
}
