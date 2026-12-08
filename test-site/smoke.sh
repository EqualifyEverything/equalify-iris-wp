#!/usr/bin/env bash
#
# One PDF from upload to tagged link, against the mock Iris, on the test site.
#
# WHAT IT CHECKS
#
#   - A PDF linked only from a draft page is refused.
#   - A PDF linked from a published page is queued, uploaded, tagged and saved
#     within a few runs of the job.
#   - Logged out, the page links to the tagged version, and it is a PDF.
#   - The PDF's own address, with no `?v=`, serves the tagged version, and the
#     original is kept beside it.
#   - Deleting the tagged version puts the original back at that address.
#   - A tagged copy saved beside the original, as 0.2.x did, is moved into place
#     by the next run.
#   - The plugin wrote nothing to debug.log while it did all that.
#
# WHAT IT LEAVES BEHIND
#
#   Nothing it made: its pages and PDFs are deleted, and the API address is put
#   back. It does run the whole network's job, so on a site with automatic tagging
#   on, other PDFs may be tagged by the mock while it runs.
#
#   It refuses to start while PDFs are waiting at a real Iris, because pointing at
#   the mock would lose them.
#
# USAGE
#
#   ./setup.sh && ./smoke.sh

set -euo pipefail

cd "$(dirname "$0")"

SITE_URL="https://equalify-iris-test.ddev.site"
MOCK_URL="http://127.0.0.1:8099/v1"
CONTAINER_SAMPLES="/var/www/html/samples"
RUNS=6

ok() {
	printf 'ok    %s\n' "$1"
}

# Any other command that fails ends the script under `set -e`. Say which, rather than stopping
# with no message.
trap 'printf "FAIL  line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR

fail() {
	printf 'FAIL  %s\n' "$1" >&2
	exit 1
}

wpq() {
	ddev wp "$@" 2>&1 | tr -d '\r'
}

# The MD5 of what a URL serves, as a visitor gets it.
served_md5() {
	curl -sk "$1" | openssl md5 | awk '{print $NF}'
}

# Run the job until the PDF is tagged. A site with a PDF at Iris is next due in
# two minutes; waking it stands in for the wait.
run_until_tagged() {
	status=""
	for i in $(seq 1 "$RUNS"); do
		[ "$i" -gt 1 ] && wpq eval 'Equalify_Iris_Runner::wake();' >/dev/null
		wpq equalify-iris run | sed 's/^/      /'
		status="$(wpq eval "echo Equalify_Iris_Tagger::status( ${pdf} );" | tail -1)"
		[ "$status" = "tagged" ] && break
		[ "$status" = "failed" ] && break
	done

	if [ "$status" != "tagged" ]; then
		error="$(wpq eval "echo Equalify_Iris_Tagger::error( ${pdf} );" | tail -1)"
		fail "After ${RUNS} runs the PDF is '${status}'. ${error}"
	fi
	ok "tagged after ${i} runs"
}

# The kept original's full path, or nothing.
kept_path() {
	wpq eval "\$f = get_post_meta( ${pdf}, '_equalify_iris_original', true ); echo \$f ? wp_get_upload_dir()['basedir'] . '/' . \$f : '';" | tail -1
}

# ---------------------------------------------------------------------------
# Where the network points now, so it can be put back.

before="$(ddev wp network meta get 1 equalify_iris_api_url 2>/dev/null | tr -d '\r' || true)"

if [ "$before" != "$MOCK_URL" ]; then
	at_iris="$(wpq eval 'echo Equalify_Iris_Runner::count_at_iris();' | tail -1)"

	if [ "${at_iris:-0}" != "0" ]; then
		fail "${at_iris} PDFs are waiting at ${before:-the default Iris}. Let them finish, or they would be lost to the mock."
	fi
fi

page=""
draft_page=""
pdf=""
draft_pdf=""
too_long=""

cleanup() {
	# PDFs on any site that the page-limit check below re-queued, back to failed,
	# before the address is put back: queued, the site's own cron would upload
	# them to the real Iris.
	if [ -n "$too_long" ]; then
		ddev wp eval "
			foreach ( (array) json_decode( '${too_long}', true ) as \$site => \$pdfs ) {
				switch_to_blog( (int) \$site );
				foreach ( \$pdfs as \$id => \$meta ) {
					foreach ( \$meta as \$key => \$value ) { update_post_meta( (int) \$id, \$key, \$value ); }
					delete_post_meta( (int) \$id, Equalify_Iris_Tagger::META_SESSION );
				}
				Equalify_Iris_Progress::save();
				restore_current_blog();
			}
		" >/dev/null 2>&1 || true
	fi

	for id in $page $draft_page $pdf $draft_pdf; do
		ddev wp post delete "$id" --force --quiet >/dev/null 2>&1 || true
	done

	if [ -z "$before" ]; then
		ddev wp network meta delete 1 equalify_iris_api_url >/dev/null 2>&1 || true
	else
		ddev wp network meta update 1 equalify_iris_api_url "$before" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

./bin/start-mock-iris.sh >/dev/null || fail "The mock Iris did not start. See /tmp/mock-iris.log in the web container."
ok "mock Iris answering at ${MOCK_URL}"

log_lines="$(ddev exec "{ wc -l < wp/wp-content/debug.log; } 2>/dev/null || echo 0" | tr -d '\r ')"

# ---------------------------------------------------------------------------
# A PDF on a draft page, and one on a published page.

ddev exec php /var/www/html/bin/make-sample-pdf.php "${CONTAINER_SAMPLES}/smoke-test.pdf" 2 "Smoke Test" >/dev/null
ddev exec php /var/www/html/bin/make-sample-pdf.php "${CONTAINER_SAMPLES}/smoke-draft.pdf" 1 "Smoke Test Draft" >/dev/null

pdf="$(ddev wp media import "${CONTAINER_SAMPLES}/smoke-test.pdf" --porcelain 2>/dev/null | tail -1 | tr -d '\r')"
draft_pdf="$(ddev wp media import "${CONTAINER_SAMPLES}/smoke-draft.pdf" --porcelain 2>/dev/null | tail -1 | tr -d '\r')"
pdf_url="$(wpq eval "echo wp_get_attachment_url( ${pdf} );" | tail -1)"
draft_url="$(wpq eval "echo wp_get_attachment_url( ${draft_pdf} );" | tail -1)"

slug="smoke-test-$(date +%s)"
page="$(ddev wp post create --post_type=page --post_status=publish --post_title="Smoke Test" --post_name="$slug" \
	--post_content="<p><a href=\"${pdf_url}\">The smoke test PDF</a></p>" --porcelain 2>/dev/null | tail -1 | tr -d '\r')"
draft_page="$(ddev wp post create --post_type=page --post_status=draft --post_title="Smoke Test Draft" \
	--post_content="<p><a href=\"${draft_url}\">Not public yet</a></p>" --porcelain 2>/dev/null | tail -1 | tr -d '\r')"

# ---------------------------------------------------------------------------
# Queue them. A site that has not read its content yet needs a run first.

# Captured, then searched: `grep -q` stops reading early, and under pipefail that can turn a match
# into a failure.
out="$(wpq equalify-iris tag "$pdf" || true)"
if ! grep -qF "Queued ${pdf}." <<<"$out"; then
	wpq equalify-iris run >/dev/null
	out="$(wpq equalify-iris tag "$pdf" || true)"
	grep -qF "Queued ${pdf}." <<<"$out" || fail "The PDF on a published page was not queued."
fi
ok "the PDF on a published page is queued"

out="$(wpq equalify-iris tag "$draft_pdf" || true)"
if grep -qF "Queued ${draft_pdf}." <<<"$out"; then
	fail "The PDF on a draft page was queued. Only PDFs visitors can reach may be sent."
fi
ok "the PDF on a draft page is refused"

# ---------------------------------------------------------------------------
# Run the job until it is tagged.

original_md5="$(served_md5 "$pdf_url")"
run_until_tagged

# ---------------------------------------------------------------------------
# What a visitor sees.

tagged_url="$(wpq eval "echo Equalify_Iris_Tagger::tagged_url( ${pdf} );" | tail -1)" \
	|| fail "Could not read the tagged address: ${tagged_url:-no output}"
[ -n "$tagged_url" ] || fail "The PDF is tagged but has no tagged address."

html="$(curl -sk "${SITE_URL}/${slug}/")" || fail "Logged out, ${SITE_URL}/${slug}/ did not load (curl exit $?)."
tagged_path="${tagged_url#*://*/}"
grep -qF "${tagged_path%%\?*}" <<<"$html" || fail "Logged out, the page does not link to the tagged copy (${tagged_url})."
grep -qF "${pdf_url}\"" <<<"$html" && fail "Logged out, the page still links to the original PDF."
ok "logged out, the page links to the tagged copy"

# To a file, not into `head`: on a large PDF curl would die writing to a closed pipe.
curl -sk -o "${TMPDIR:-/tmp}/smoke-tagged.pdf" "${tagged_url//&#038;/&}" || true
head="$(head -c 5 "${TMPDIR:-/tmp}/smoke-tagged.pdf" 2>/dev/null || true)"
rm -f "${TMPDIR:-/tmp}/smoke-tagged.pdf"
[ "$head" = "%PDF-" ] || fail "The tagged copy is not served as a PDF (${tagged_url})."
ok "the tagged copy is a PDF"

# ---------------------------------------------------------------------------
# The PDF's own address. Old links, bookmarks and search results never reach
# WordPress, so the file there has to be the tagged version itself.

tagged_md5="$(wpq eval "echo get_post_meta( ${pdf}, '_equalify_iris_hash', true );" | tail -1)"
[ "$(served_md5 "$pdf_url")" = "$tagged_md5" ] || fail "The PDF's own address (${pdf_url}) does not serve the tagged version."
[ "$tagged_md5" != "$original_md5" ] || fail "The tagged version is the same file as the original."
kept="$(kept_path)"
[ -n "$kept" ] && [ "$(wpq eval "echo md5_file( '${kept}' );" | tail -1)" = "$original_md5" ] \
	|| fail "The original was not kept beside the tagged version (${kept:-nothing recorded})."
ok "the PDF's own address serves the tagged version, and the original is kept"

# ---------------------------------------------------------------------------
# Deleting the tagged version puts the original back.

out="$(wpq equalify-iris remove "$pdf" || true)"
grep -qF "back at its address" <<<"$out" || fail "Deleting the tagged version failed: ${out}"
[ "$(served_md5 "$pdf_url")" = "$original_md5" ] || fail "After deleting the tagged version, ${pdf_url} does not serve the original."
[ "$(wpq eval "echo file_exists( '${kept}' ) ? 'yes' : 'no';" | tail -1)" = "no" ] || fail "The kept original is still there after being put back."
ok "deleting the tagged version puts the original back at its address"

# ---------------------------------------------------------------------------
# A PDF tagged by 0.2.x: its tagged copy is `name-accessible.pdf`, beside the
# untouched original. Tag it again, then put it back the way 0.2.x left it.

out="$(wpq equalify-iris tag "$pdf" || true)"
grep -qF "Queued ${pdf}." <<<"$out" || fail "The PDF could not be queued again: ${out}"
run_until_tagged

wpq eval "
	\$id   = ${pdf};
	\$path = get_attached_file( \$id );
	\$file = get_post_meta( \$id, '_wp_attached_file', true );
	\$old  = dirname( \$path ) . '/' . pathinfo( \$path, PATHINFO_FILENAME ) . '-accessible.pdf';
	rename( \$path, \$old );
	rename( wp_get_upload_dir()['basedir'] . '/' . get_post_meta( \$id, '_equalify_iris_original', true ), \$path );
	\$rel = ( '.' === dirname( \$file ) ? '' : dirname( \$file ) . '/' ) . basename( \$old );
	update_post_meta( \$id, '_equalify_iris_file', \$rel );
	delete_post_meta( \$id, '_equalify_iris_original' );
	delete_post_meta( \$id, '_equalify_iris_hash' );
	\$map = Equalify_Iris_Settings::link_map();
	\$map[ \$file ] = \$rel . '?v=1';
	Equalify_Iris_Settings::set_link_map( \$map );
	delete_option( Equalify_Iris_Tagger::MOVED );
" >/dev/null
[ "$(served_md5 "$pdf_url")" = "$original_md5" ] || fail "Could not put the PDF back the way 0.2.x left it."

wpq eval 'Equalify_Iris_Runner::wake();' >/dev/null
wpq equalify-iris run | sed 's/^/      /'
[ -z "$(wpq eval "echo get_post_meta( ${pdf}, '_equalify_iris_file', true );" | tail -1)" ] || fail "The run did not move the 0.2.x copy into place."
[ "$(served_md5 "$pdf_url")" = "$(wpq eval "echo get_post_meta( ${pdf}, '_equalify_iris_hash', true );" | tail -1)" ] \
	|| fail "After moving the 0.2.x copy, ${pdf_url} does not serve the tagged version."
[ "$(wpq eval "echo md5_file( '$(kept_path)' );" | tail -1)" = "$original_md5" ] || fail "After moving the 0.2.x copy, the original was not kept."
ok "a 0.2.x tagged copy is moved to the PDF's own address"

# ---------------------------------------------------------------------------
# Iris raises its page limit: a PDF it refused for length is tried again. The
# mock's /limits says 50; the network is made to remember 1, and the PDF to have
# been refused at that.

# Every site's PDFs already refused for length, to put back in cleanup().
# shellcheck disable=SC2016 # PHP, not shell.
too_long="$(wpq eval '
	global $wpdb;
	$all = array();
	foreach ( get_sites( array( "fields" => "ids", "number" => 0 ) ) as $site ) {
		switch_to_blog( $site );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Equalify_Iris_Tagger::META_STATUS, Equalify_Iris_Tagger::FAILED ) );
		foreach ( $ids as $id ) {
			$error = Equalify_Iris_Tagger::error( (int) $id );
			if ( preg_match( Equalify_Iris_Tagger::TOO_LONG, $error ) ) {
				$all[ $site ][ $id ] = array( Equalify_Iris_Tagger::META_STATUS => Equalify_Iris_Tagger::FAILED, Equalify_Iris_Tagger::META_ERROR => $error, Equalify_Iris_Tagger::META_SINCE => get_post_meta( (int) $id, Equalify_Iris_Tagger::META_SINCE, true ) );
			}
		}
		restore_current_blog();
	}
	echo wp_json_encode( (object) $all, JSON_HEX_APOS );
' | tail -1)"

wpq eval "
	update_post_meta( ${pdf}, Equalify_Iris_Tagger::META_STATUS, Equalify_Iris_Tagger::FAILED );
	update_post_meta( ${pdf}, Equalify_Iris_Tagger::META_ERROR, 'This PDF has 2 pages; the maximum supported is 1. Please split it.' );
	Equalify_Iris_Settings::set_max_pages( 1 );
	update_option( Equalify_Iris_Tagger::PAGES_SEEN, 1, false );
	delete_site_option( Equalify_Iris_Runner::LIMITS_CHECKED );
" >/dev/null
wpq equalify-iris run | sed 's/^/      /'
[ "$(wpq eval 'echo Equalify_Iris_Settings::max_pages();' | tail -1)" = "50" ] || fail "The run did not read the mock's page limit."
status="$(wpq eval "echo Equalify_Iris_Tagger::status( ${pdf} );" | tail -1)"
case "$status" in queued | working | tagged) ;; *) fail "A PDF refused for length was not tried again when the limit rose (status: ${status})." ;; esac
ok "a PDF refused for length is tried again when Iris raises its limit"

# ---------------------------------------------------------------------------
# The progress API: 404 while it is off; when on, the network's numbers are the
# sum of its sites'.

progress_before="$(wpq eval 'echo (int) Equalify_Iris_Settings::public_progress();' | tail -1)"
api="${SITE_URL}/wp-json/equalify-iris/v1/progress"

wpq eval 'Equalify_Iris_Settings::set_public_progress( false );' >/dev/null
[ "$(curl -sk -o /dev/null -w '%{http_code}' "$api")" = "404" ] || fail "The progress API answered while it was off."

wpq eval "Equalify_Iris_Settings::set_public_progress( true ); Equalify_Iris_Progress::save(); delete_site_transient( 'equalify_iris_progress' ); delete_site_transient( 'equalify_iris_progress_1_100' );" >/dev/null
network="$(curl -sk "$api")"
sites="$(curl -sk "${api}/sites")"
wpq eval "Equalify_Iris_Settings::set_public_progress( (bool) ${progress_before:-0} );" >/dev/null

[ "$(jq -r '.public_pdfs' <<<"$network")" = "$(jq '[.sites[].public_pdfs] | add' <<<"$sites")" ] \
	&& [ "$(jq -r '.sites_counted' <<<"$network")" = "$(jq -r '.total' <<<"$sites")" ] \
	|| fail "The progress API's network totals do not match its sites: ${network}"
ok "the progress API is off until turned on, and its totals match its sites"

# ---------------------------------------------------------------------------
# Nothing the plugin said in debug.log.

new_log="$(ddev exec "tail -n +$((log_lines + 1)) wp/wp-content/debug.log 2>/dev/null || true" | tr -d '\r')"
if grep -i 'equalify-iris' <<<"$new_log"; then
	fail "The plugin wrote the lines above to debug.log."
fi
ok "nothing from the plugin in debug.log"

echo
echo "Smoke test passed."
