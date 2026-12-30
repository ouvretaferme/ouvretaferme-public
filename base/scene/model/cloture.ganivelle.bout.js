// Généré par Blender depuis cloture.ganivelle.bout.blend (skill 3d). Se retouche dans Blender puis se réexporte.
export function build(THREE) {
	const part = (color, positions, sway = 1, name, normals) => {
		const geometry = new THREE.BufferGeometry();
		geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
		if(normals) {
			geometry.setAttribute('normal', new THREE.Float32BufferAttribute(normals, 3));
		} else {
			geometry.computeVertexNormals();
		}
		return name === undefined ? { geometry, color, sway } : { geometry, color, sway, name };
	};
	return { d: 0.114, h: 1.32, parts: [
		part('#c79a62', [0.0574, 0, 0.0177, 0.0507, 1.2, 0.0157, 0.0008, 1.2, 0.053, 0.0574, 0, 0.0177, 0.0008, 1.2, 0.053, 0.0009, 0, 0.06, 0.0009, 0, 0.06, 0.0008, 1.2, 0.053, -0.0502, 1.2, 0.0171, 0.0009, 0, 0.06, -0.0502, 1.2, 0.0171, -0.0568, 0, 0.0194, -0.0568, 0, 0.0194, -0.0502, 1.2, 0.0171, -0.0318, 1.2, -0.0425, -0.0568, 0, 0.0194, -0.0318, 1.2, -0.0425, -0.036, 0, -0.0481, -0.036, 0, -0.0481, -0.0318, 1.2, -0.0425, 0.0306, 1.2, -0.0433, -0.036, 0, -0.0481, 0.0306, 1.2, -0.0433, 0.0346, 0, -0.0491, 0.0346, 0, -0.0491, 0.0306, 1.2, -0.0433, 0.0507, 1.2, 0.0157, 0.0346, 0, -0.0491, 0.0507, 1.2, 0.0157, 0.0574, 0, 0.0177, 0.0507, 1.2, 0.0157, 0.006, 1.32, 0.004, 0.0008, 1.2, 0.053, 0.0008, 1.2, 0.053, 0.006, 1.32, 0.004, -0.0502, 1.2, 0.0171, -0.0502, 1.2, 0.0171, 0.006, 1.32, 0.004, -0.0318, 1.2, -0.0425, -0.0318, 1.2, -0.0425, 0.006, 1.32, 0.004, 0.0306, 1.2, -0.0433, 0.0306, 1.2, -0.0433, 0.006, 1.32, 0.004, 0.0507, 1.2, 0.0157], 0),
	] };
}
