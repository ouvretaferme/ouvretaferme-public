// Généré par Blender depuis cloture.mouton.bout.blend (skill 3d). Se retouche dans Blender puis se réexporte.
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
	return { d: 0.119, h: 1.3, parts: [
		part('#6f4b32', [0.0594, 0, 0, 0.052, 1.2355, 0, 0.026, 1.2516, 0.045, 0.0594, 0, 0, 0.026, 1.2516, 0.045, 0.0297, 0, 0.0514, 0.0297, 0, 0.0514, 0.026, 1.2516, 0.045, -0.026, 1.2839, 0.045, 0.0297, 0, 0.0514, -0.026, 1.2839, 0.045, -0.0297, 0, 0.0514, -0.0297, 0, 0.0514, -0.026, 1.2839, 0.045, -0.052, 1.3, 0, -0.0297, 0, 0.0514, -0.052, 1.3, 0, -0.0594, 0, 0, -0.0594, 0, 0, -0.052, 1.3, 0, -0.026, 1.2839, -0.045, -0.0594, 0, 0, -0.026, 1.2839, -0.045, -0.0297, 0, -0.0514, -0.0297, 0, -0.0514, -0.026, 1.2839, -0.045, 0.026, 1.2516, -0.045, -0.0297, 0, -0.0514, 0.026, 1.2516, -0.045, 0.0297, 0, -0.0514, 0.0297, 0, -0.0514, 0.026, 1.2516, -0.045, 0.052, 1.2355, 0, 0.0297, 0, -0.0514, 0.052, 1.2355, 0, 0.0594, 0, 0], 0),
		part('#c79a62', [0.052, 1.2355, 0, 0.026, 1.2516, -0.045, -0.026, 1.2839, -0.045, 0.052, 1.2355, 0, -0.026, 1.2839, -0.045, -0.052, 1.3, 0, 0.052, 1.2355, 0, -0.052, 1.3, 0, -0.026, 1.2839, 0.045, 0.052, 1.2355, 0, -0.026, 1.2839, 0.045, 0.026, 1.2516, 0.045], 0),
	] };
}
