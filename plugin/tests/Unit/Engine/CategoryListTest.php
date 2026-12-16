<?php
/**
 * Gate P11 (specs/07 §7 rows E1-E7 and E11) — the categories of one product, and the per-push cap.
 *
 * @package LaunchUp\SalesConnector
 */

declare( strict_types=1 );

namespace LaunchUp\SalesConnector\Tests\Unit\Engine;

use LaunchUp\SalesConnector\CategoryList;
use PHPUnit\Framework\TestCase;

/**
 * Every rule that keeps a push from being refused lives in CategoryList, so it is proven here
 * without WordPress. Method names carry the row id (test_e<n>_...) so the testdox output lists them.
 */
final class CategoryListTest extends TestCase {

	/**
	 * One term as CatalogueSource hands it over.
	 *
	 * @param int    $id   Term id.
	 * @param string $name Raw name as WordPress stores it.
	 * @return array{id: int, name: string}
	 */
	private function term( int $id, string $name ): array {
		return array(
			'id'   => $id,
			'name' => $name,
		);
	}

	/**
	 * The expected shape of one sent category.
	 *
	 * @param int    $id        Term id.
	 * @param string $name      Name as sent.
	 * @param bool   $isDefault Whether it is the default category.
	 * @return array{external_ref: string, name: string, is_default: bool}
	 */
	private function sent( int $id, string $name, bool $isDefault = false ): array {
		return array(
			'external_ref' => 'wc_cat:' . $id,
			'name'         => $name,
			'is_default'   => $isDefault,
		);
	}

	/**
	 * E1: a normal product, terms in any order, come out sorted by id.
	 */
	public function test_e1_normal_product_sorted_by_term_id(): void {
		$result = CategoryList::forProduct(
			1042,
			array( $this->term( 12, 'Hoodies' ), $this->term( 7, 'Merch' ) ),
			0
		);

		$this->assertSame(
			array( $this->sent( 7, 'Merch' ), $this->sent( 12, 'Hoodies' ) ),
			$result['categories']
		);
		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( 0, $result['capped'] );
	}

	/**
	 * E2: WordPress stores & < > as entities; the shop shows the decoded text, and so do we.
	 */
	public function test_e2_entities_are_decoded_once(): void {
		$result = CategoryList::forProduct(
			1,
			array(
				$this->term( 1, 'T-shirts &amp; tops' ),
				$this->term( 2, '&lt;b&gt;' ),
				$this->term( 3, '"x" and \'y\'' ),
				$this->term( 4, '&amp;amp;' ),
				$this->term( 5, 'Caf&eacute;' ),
			),
			0
		);

		$names = array_column( $result['categories'], 'name' );
		$this->assertSame(
			array( 'T-shirts & tops', '<b>', '"x" and \'y\'', '&amp;', 'Café' ),
			$names
		);
		$this->assertSame( array(), $result['skipped'] );
	}

	/**
	 * E3: names at and over the limits.
	 */
	public function test_e3_names_at_the_limits(): void {
		$emoji       = "\xF0\x9F\x98\x80";
		$noBreakOnly = "\xC2\xA0";

		$sendable = CategoryList::forProduct(
			1,
			array(
				$this->term( 1, str_repeat( 'a', 200 ) ),
				$this->term( 2, str_repeat( $emoji, 200 ) ),
				$this->term( 3, $noBreakOnly ),
			),
			0
		);
		$this->assertSame( array(), $sendable['skipped'], '200 code points, 200 emoji and one no-break space are all sendable' );
		$this->assertSame( array( 1, 2, 3 ), array_map( 'intval', str_replace( 'wc_cat:', '', array_column( $sendable['categories'], 'external_ref' ) ) ) );
		$this->assertSame( $noBreakOnly, $sendable['categories'][2]['name'], 'a name of only no-break spaces is kept as it is' );

		$refused = CategoryList::forProduct(
			1,
			array(
				$this->term( 1, '   ' ),
				$this->term( 2, str_repeat( 'a', 201 ) ),
				$this->term( 3, "\xC3\x28" ),
				$this->term( 4, "ab\0cd" ),
			),
			0
		);
		$this->assertSame( array(), $refused['categories'], 'empty after trim, 201 code points, invalid UTF-8 and a NUL byte are all skipped' );
		$this->assertSame( array( 1, 2, 3, 4 ), $refused['skipped'] );
	}

	/**
	 * E3: an invalid name that sorts before valid ones must not leave a gap in the list.
	 */
	public function test_e3_skipping_leaves_a_list_not_a_map(): void {
		$result = CategoryList::forProduct(
			1,
			array( $this->term( 1, '' ), $this->term( 2, 'Two' ), $this->term( 3, 'Three' ) ),
			0
		);

		$this->assertCount( 2, $result['categories'] );
		$this->assertTrue( array_is_list( $result['categories'] ), 'a PHP array with gaps would encode as a JSON object' );
		$this->assertStringStartsWith( '[', (string) json_encode( $result['categories'] ) );
		$this->assertSame( array( 1 ), $result['skipped'] );
	}

	/**
	 * E4: over 50 valid categories, the 50 lowest ids are kept; skipping comes before the cap.
	 */
	public function test_e4_over_fifty_keeps_the_lowest_ids(): void {
		$terms = array();
		for ( $id = 51; $id >= 1; $id-- ) {
			$terms[] = $this->term( $id, 'Category ' . $id );
		}

		$result = CategoryList::forProduct( 1, $terms, 0 );

		$this->assertCount( 50, $result['categories'] );
		$this->assertSame( 'wc_cat:1', $result['categories'][0]['external_ref'] );
		$this->assertSame( 'wc_cat:50', $result['categories'][49]['external_ref'] );
		$this->assertSame( 51, $result['capped'] );
		$this->assertTrue( array_is_list( $result['categories'] ) );
	}

	/**
	 * E4: the lowest id has an empty name, so 50 valid ones remain and nothing is capped.
	 */
	public function test_e4_skipping_comes_before_the_cap(): void {
		$terms = array( $this->term( 1, '' ) );
		for ( $id = 2; $id <= 51; $id++ ) {
			$terms[] = $this->term( $id, 'Category ' . $id );
		}

		$result = CategoryList::forProduct( 1, $terms, 0 );

		$this->assertCount( 50, $result['categories'] );
		$this->assertSame( 'wc_cat:2', $result['categories'][0]['external_ref'] );
		$this->assertSame( 'wc_cat:51', $result['categories'][49]['external_ref'] );
		$this->assertSame( array( 1 ), $result['skipped'] );
		$this->assertSame( 0, $result['capped'] );
	}

	/**
	 * E5: duplicate ids and junk ids collapse to what is real.
	 */
	public function test_e5_duplicates_and_junk_ids(): void {
		$result = CategoryList::forProduct(
			1,
			array(
				$this->term( 12, 'Hoodies' ),
				$this->term( 12, 'Hoodies' ),
				$this->term( 0, 'Zero' ),
				$this->term( -3, 'Negative' ),
			),
			0
		);

		$this->assertSame( array( $this->sent( 12, 'Hoodies' ) ), $result['categories'] );
		$this->assertSame( array(), $result['skipped'], 'a junk id has no name to complain about' );
	}

	/**
	 * E6: the default category is flagged, and with no default nothing is.
	 */
	public function test_e6_default_category_flag(): void {
		$terms = array( $this->term( 15, 'Geen categorie' ), $this->term( 20, 'Hoodies' ) );

		$withDefault = CategoryList::forProduct( 1, $terms, 15 );
		$this->assertSame(
			array( $this->sent( 15, 'Geen categorie', true ), $this->sent( 20, 'Hoodies', false ) ),
			$withDefault['categories']
		);

		$noDefault = CategoryList::forProduct( 1, $terms, 0 );
		$this->assertSame(
			array( $this->sent( 15, 'Geen categorie', false ), $this->sent( 20, 'Hoodies', false ) ),
			$noDefault['categories']
		);
	}

	/**
	 * E7: no category at all is an empty list, never null.
	 */
	public function test_e7_no_category_is_an_empty_list(): void {
		$result = CategoryList::forProduct( 1, array(), 15 );

		$this->assertSame( array(), $result['categories'] );
		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( 0, $result['capped'] );
		$this->assertSame( '[]', json_encode( $result['categories'] ) );
	}

	/**
	 * One catalogue entry carrying the given category refs.
	 *
	 * @param string       $ref  Product ref.
	 * @param array<string> $cats Category refs.
	 * @return array<string, mixed>
	 */
	private function entry( string $ref, array $cats ): array {
		$list = array();
		foreach ( $cats as $cat ) {
			$list[] = array(
				'external_ref' => $cat,
				'name'         => 'Name of ' . $cat,
				'is_default'   => false,
			);
		}
		return array(
			'external_ref' => $ref,
			'name'         => 'Product ' . $ref,
			'status'       => 'publish',
			'price'        => 9.5,
			'categories'   => $list,
		);
	}

	/**
	 * The category refs of an entry, in order.
	 *
	 * @param array<string, mixed> $entry Catalogue entry.
	 * @return array<int, string>
	 */
	private function refsOf( array $entry ): array {
		return array_column( $entry['categories'], 'external_ref' );
	}

	/**
	 * E11: the distinct cap removes the categories that would be the 4th distinct one.
	 */
	public function test_e11_distinct_cap_removes_the_overflow(): void {
		$entries = array(
			$this->entry( 'wc:1', array( 'a', 'b' ) ),
			$this->entry( 'wc:2', array( 'b', 'c' ) ),
			$this->entry( 'wc:3', array( 'd' ) ),
		);

		$result = CategoryList::capDistinct( $entries, 3 );

		$this->assertSame( 1, $result['removed'] );
		$this->assertCount( 3, $result['entries'] );
		$this->assertSame( array( 'a', 'b' ), $this->refsOf( $result['entries'][0] ) );
		$this->assertSame( array( 'b', 'c' ), $this->refsOf( $result['entries'][1] ) );
		$this->assertSame( array(), $this->refsOf( $result['entries'][2] ) );
		foreach ( $result['entries'] as $entry ) {
			$this->assertTrue( array_is_list( $entry['categories'] ) );
		}
		$this->assertSame( 'wc:3', $result['entries'][2]['external_ref'], 'the rest of the entry is untouched' );
		$this->assertSame( 9.5, $result['entries'][2]['price'] );
	}

	/**
	 * E11: a category already among the kept ones stays, wherever it shows up later.
	 */
	public function test_e11_distinct_cap_keeps_known_refs_later_on(): void {
		$entries = array(
			$this->entry( 'wc:1', array( 'a', 'b' ) ),
			$this->entry( 'wc:2', array( 'c' ) ),
			$this->entry( 'wc:3', array( 'd', 'a' ) ),
		);

		$result = CategoryList::capDistinct( $entries, 3 );

		$this->assertSame( 1, $result['removed'] );
		$this->assertSame( array( 'a', 'b' ), $this->refsOf( $result['entries'][0] ) );
		$this->assertSame( array( 'c' ), $this->refsOf( $result['entries'][1] ) );
		$this->assertSame( array( 'a' ), $this->refsOf( $result['entries'][2] ), 'a is already kept, d is the 4th distinct' );
		foreach ( $result['entries'] as $entry ) {
			$this->assertTrue( array_is_list( $entry['categories'] ) );
		}
	}

	/**
	 * E11: first by appearance (not lowest by key), and `removed` counts occurrences (not refs).
	 *
	 * With a cap of 3 the kept refs are d, c, a, in the order they show up. Ref b is the 4th
	 * distinct one and is removed twice, so a version that keeps the lowest refs, or that counts
	 * distinct refs, gives a different answer.
	 */
	public function test_e11_distinct_cap_is_first_by_appearance_and_counts_occurrences(): void {
		$entries = array(
			$this->entry( 'wc:1', array( 'd', 'c' ) ),
			$this->entry( 'wc:2', array( 'a' ) ),
			$this->entry( 'wc:3', array( 'b', 'd' ) ),
			$this->entry( 'wc:4', array( 'b' ) ),
		);

		$result = CategoryList::capDistinct( $entries, 3 );

		$this->assertSame( 2, $result['removed'] );
		$this->assertSame( array( 'd', 'c' ), $this->refsOf( $result['entries'][0] ) );
		$this->assertSame( array( 'a' ), $this->refsOf( $result['entries'][1] ) );
		$this->assertSame( array( 'd' ), $this->refsOf( $result['entries'][2] ) );
		$this->assertSame( array(), $this->refsOf( $result['entries'][3] ) );
		foreach ( $result['entries'] as $entry ) {
			$this->assertTrue( array_is_list( $entry['categories'] ) );
		}
	}

	/**
	 * E11: under the default cap of 500 nothing changes.
	 */
	public function test_e11_distinct_cap_default_leaves_a_small_catalogue_alone(): void {
		$entries = array(
			$this->entry( 'wc:1', array( 'a', 'b' ) ),
			$this->entry( 'wc:2', array( 'b', 'c' ) ),
			$this->entry( 'wc:3', array( 'd' ) ),
		);

		$result = CategoryList::capDistinct( $entries );

		$this->assertSame( 0, $result['removed'] );
		$this->assertSame( $entries, $result['entries'] );
	}
}
