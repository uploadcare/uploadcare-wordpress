const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		uploader: path.resolve( __dirname, 'src/uploader/index.js' ),
		media: path.resolve( __dirname, 'src/media/index.js' ),
		editor: path.resolve( __dirname, 'src/editor/index.js' ),
		admin: path.resolve( __dirname, 'src/admin/index.js' ),
		browse: path.resolve( __dirname, 'src/browse/index.js' ),
		'block/index': path.resolve( __dirname, 'src/block/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
	plugins: [
		...defaultConfig.plugins,
		new ( require( 'copy-webpack-plugin' ) )( {
			patterns: [
				{ from: 'src/block/block.json', to: 'block/block.json' },
			],
		} ),
	],
};
