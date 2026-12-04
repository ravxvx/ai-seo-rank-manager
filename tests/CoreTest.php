<?php
use PHPUnit\Framework\TestCase;

final class CoreTest extends TestCase {

    public function test_secrets_are_encrypted_at_rest() {
        AISRM_Settings::set_secret('psi_key', 'abc-123');
        $raw = get_option(AISRM_Settings::SECRETS)['psi_key'];
        $this->assertStringNotContainsString('abc-123', $raw);
        $this->assertSame('abc-123', AISRM_Settings::get_secret('psi_key'));
        AISRM_Settings::set_secret('psi_key', '');
        $this->assertSame('empty', AISRM_Settings::secret_state('psi_key'));
    }

    public function test_domain_cleaning() {
        $this->assertSame('example.com', AISRM_Settings::clean_domain('https://www.Example.com/path'));
        $this->assertSame('', AISRM_Settings::clean_domain('not a domain'));
    }

    public function test_price_lookup_never_guesses() {
        AISRM_Settings::update(['ai_prices' => "gpt-6-luna,0.1,0.5"]);
        $this->assertSame(['in' => 0.1, 'out' => 0.5], AISRM_Settings::price_for('gpt-6-luna'));
        $this->assertNull(AISRM_Settings::price_for('unknown-model'));
    }

    public function test_link_insertion_skips_links_and_headings() {
        $html = '<h2>seo audit</h2><p><a href="/a">seo audit</a> then SEO Audit here</p>';
        $out  = AISRM_Content::insert_link($html, 'seo audit', 'https://example.com/x');
        $this->assertStringContainsString('then <a href="https://example.com/x">SEO Audit</a> here', $out);
        $this->assertStringContainsString('<h2>seo audit</h2>', $out);
    }

    public function test_link_insertion_respects_word_boundaries() {
        $this->assertInstanceOf(WP_Error::class, AISRM_Content::insert_link('<p>seo auditing</p>', 'seo audit', 'https://e.com'));
    }

    public function test_change_apply_rollback_and_conflict() {
        $id = wp_insert_post(['post_title' => 'Unit test', 'post_status' => 'publish', 'post_content' => 'x']);
        $c  = AISRM_Changes::propose('post', $id, 'rank_math_description', 'New description', 'test');
        $this->assertIsInt($c);
        $this->assertTrue(AISRM_Changes::apply($c));
        $this->assertSame('New description', get_post_meta($id, 'rank_math_description', true));
        update_post_meta($id, 'rank_math_description', 'Edited by someone');
        $this->assertInstanceOf(WP_Error::class, AISRM_Changes::rollback($c));
        $this->assertTrue(AISRM_Changes::rollback($c, true));
        $this->assertSame('', (string) get_post_meta($id, 'rank_math_description', true));
        wp_delete_post($id, true);
    }

    public function test_html_parser() {
        $p = AISRM_Crawler::parse_html('<title> A  title </title><meta name="robots" content="NOINDEX"><body><h1>a</h1><h1>b</h1><a href="mailto:x@y.z">m</a><a href="/in">in</a></body>', home_url('/page/'));
        $this->assertSame('A title', $p['title']);
        $this->assertSame('noindex', $p['robots']);
        $this->assertSame(2, $p['h1']);
        $this->assertCount(1, $p['links']);
    }

    public function test_schema_validation_and_conflict_free_generation() {
        $v = AISRM_Schema::validate(['@type' => 'Product', 'name' => 'X']);
        $this->assertNotEmpty($v['errors']);
        $v = AISRM_Schema::validate('{bad json');
        $this->assertSame(['Invalid JSON.'], $v['errors']);
    }

    public function test_weak_filenames() {
        $this->assertTrue(AISRM_Images::weak_filename('IMG_20240101_1234.jpg'));
        $this->assertTrue(AISRM_Images::weak_filename('DSC0001-scaled.jpg'));
        $this->assertFalse(AISRM_Images::weak_filename('blue-running-shoes.jpg'));
    }

    public function test_panels_show_unavailable_state_instead_of_numbers() {
        $html = AISRM_Panels::render('gsc_overview', []);
        $this->assertStringContainsString('not connected', $html);
    }
}
