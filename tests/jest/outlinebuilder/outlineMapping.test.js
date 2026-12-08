'use strict';

// config.json is a virtual ResourceLoader module (not on disk), so provide it here.
jest.mock(
	'../../../resources/ext.articleguidance.common/config.json',
	() => ( { ArticleGuidanceMatchViaPrecedence: [ 'P5008' ] } ),
	{ virtual: true }
);

const {
	selectCompetitors,
	toTypeEntries
} = require( '../../../resources/ext.articleguidance.outlinebuilder/outlineMapping.js' );

describe( 'selectCompetitors', () => {
	const human = { articleType: 'Q5', matchVia: null, hierarchyDepth: 50 };
	const book = { articleType: 'Q571', matchVia: null, hierarchyDepth: 7 };
	const writer = { articleType: 'Q36180', matchVia: 'P106', hierarchyDepth: 6 };
	const actor = { articleType: 'Q33999', matchVia: 'P106', hierarchyDepth: 3 };
	const witches = { articleType: 'Q97293037', matchVia: 'P5008', hierarchyDepth: 1 };
	const outlines = [ human, book, writer, actor, witches ];

	it( 'lets any higher tier and a deeper type of the same tier out-rank a default type', () => {
		expect( selectCompetitors( outlines, 'Q571', 7, null ) )
			.toEqual( [ human, writer, actor, witches ] );
	} );

	it( 'lets a precedence type and a deeper P106 type out-rank a P106 type', () => {
		expect( selectCompetitors( outlines, 'Q33999', 3, 'P106' ) )
			.toEqual( [ writer, witches ] );
	} );

	it( 'lets nothing of a lower tier out-rank a precedence type (T444490)', () => {
		expect( selectCompetitors( outlines, 'Q97293037', 1, 'P5008' ) ).toEqual( [] );
	} );
} );

describe( 'toTypeEntries', () => {
	it( 'makes one entry for each type of each outline', () => {
		const outlines = [
			{
				title: 'Project:Article guidance/Musician',
				articleTypes: [
					{ id: 'Q639669', matchVia: 'P106', hierarchyDepth: 4 },
					{ id: 'Q177220', matchVia: 'P106', hierarchyDepth: 5 }
				]
			},
			{
				title: 'Project:Article guidance/Book',
				articleTypes: [ { id: 'Q571', matchVia: null, hierarchyDepth: 7 } ]
			}
		];
		expect( toTypeEntries( outlines ) ).toEqual( [
			{ articleType: 'Q639669', matchVia: 'P106', hierarchyDepth: 4 },
			{ articleType: 'Q177220', matchVia: 'P106', hierarchyDepth: 5 },
			{ articleType: 'Q571', matchVia: null, hierarchyDepth: 7 }
		] );
	} );

	it( 'makes no entry for an outline without types', () => {
		const outlines = [ { title: 'Project:Article guidance/Generic', articleTypes: [] } ];
		expect( toTypeEntries( outlines ) ).toEqual( [] );
	} );
} );
