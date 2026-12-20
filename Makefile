# Makefile for InventoryCheck app release

app_name = inventorycheck
build_dir = build
release_dir = $(build_dir)/release
version = $(shell grep '^\s*<version>' appinfo/info.xml | sed 's/.*<version>\([0-9.]*\)<\/version>.*/\1/' | head -1)
archive_name = $(app_name)-$(version).tar.gz
archive_path = $(release_dir)/$(archive_name)
occ = ../../occ
SIGN_KEY := $(if $(strip $(APP_CERT_KEY_PATH)),$(APP_CERT_KEY_PATH),$(HOME)/.nextcloud/certificates/$(app_name).key)
SIGN_CRT := $(if $(strip $(APP_CERT_CRT_PATH)),$(APP_CERT_CRT_PATH),$(HOME)/.nextcloud/certificates/$(app_name).crt)
ready2publish_sign = ../../ready2publish/scripts/sign-nextcloud-appstore-archive.sh

# Production PHP has no Composer runtime deps (QR lives under lib/Vendor).
# vendor/ is require-dev only (phpunit / ocp) — never ship it.
.PHONY: release verify-release-assets verify-release verify-signature-manifest sign-release release-signed sign-tarball clean

release:
	@echo "Building $(app_name) v$(version)..."
	@mkdir -p $(release_dir)
	@staging=$$(mktemp -d) && \
		mkdir -p "$$staging/$(app_name)" && \
		rsync -a \
			--exclude='.git' \
			--exclude='.github' \
			--exclude='/$(build_dir)' \
			--exclude='/vendor' \
			--exclude='node_modules' \
			--exclude='/tests' \
			--exclude='/e2e' \
			--exclude='/docs' \
			--exclude='/.phpunit.result.cache' \
			--exclude='/test-results' \
			--exclude='/playwright-report' \
			--exclude='/blob-report' \
			--exclude='/scripts' \
			--exclude='release/*.tar.gz' \
			--exclude='release/*.asc' \
			--exclude='appinfo/signature.json' \
			--exclude='/infection.json5' \
			--exclude='/infection-security.json5' \
			--exclude='/phpunit.xml' \
			--exclude='/playwright.config.js' \
			--exclude='/package.json' \
			--exclude='/package-lock.json' \
			--exclude='/composer.lock' \
			--exclude='/.env' \
			--exclude='.env.*' \
			--exclude='*.key' \
			--exclude='*.pem' \
			--exclude='*.p12' \
			--exclude='*.pfx' \
			./ "$$staging/$(app_name)/" && \
		tar --mode='u+rwX,go+rX,go-w' --owner=0 --group=0 --numeric-owner -czf $(archive_path) -C "$$staging" $(app_name) && \
		rm -rf "$$staging"
	@echo "Created $(archive_path)"
	@bash ../../../scripts/add-app-tree-manifest.sh . $(archive_path)

verify-release: verify-release-assets

verify-release:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@if tar -tzf $(archive_path) | grep -Eq '^$(app_name)/(\.git/|node_modules/|vendor/|build/|tests/|docs/|test-results/|scripts/|\.env|\.auth/)'; then \
		echo "Error: release archive contains forbidden development or secret paths"; \
		tar -tzf $(archive_path) | grep -E '^$(app_name)/(\.git/|node_modules/|vendor/|build/|tests/|docs/|test-results/|scripts/|\.env|\.auth/)' || true; \
		exit 1; \
	fi
	@if tar -tzf $(archive_path) | grep -Eq '/(infection\.json5|phpunit\.xml|playwright\.config\.js|package\.json|package-lock\.json)$$'; then \
		echo "Error: release archive contains forbidden QA tooling files"; \
		tar -tzf $(archive_path) | grep -E '/(infection\.json5|phpunit\.xml|playwright\.config\.js|package\.json|package-lock\.json)$$' || true; \
		exit 1; \
	fi
	@echo "Release archive layout looks clean."

verify-signature-manifest:
	@test -f $(archive_path) || (echo "Error: Run 'make release-signed' first"; exit 1)
	@python3 ../../ready2publish/scripts/verify-app-signature-archive.py $(app_name) $(archive_path)
	@tmpdir=$$(mktemp -d) && \
		trap 'rm -rf "$$tmpdir"' EXIT && \
		tar -xzf $(archive_path) -C "$$tmpdir" "$(app_name)/appinfo/signature.json" && \
		sig="$$tmpdir/$(app_name)/appinfo/signature.json" && \
		if ! test -f "$$sig"; then \
			echo "Error: signature.json missing from signed archive"; \
			exit 1; \
		fi && \
		if grep -Eq '"(\.git|node_modules|vendor|build|tests|docs|test-results|scripts)\\/' "$$sig"; then \
			echo "Error: signature.json references forbidden development paths"; \
			grep -E '"(\.git|node_modules|vendor|build|tests|docs|test-results|scripts)\\/' "$$sig" || true; \
			exit 1; \
		fi
	@echo "Signature manifest sanity check passed."

clean:
	rm -rf $(build_dir)

sign-tarball:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@test -f $(ready2publish_sign) || (echo "Error: Missing $(ready2publish_sign)"; exit 1)
	@APPSTORE_SIGNING_KEY="$(SIGN_KEY)" APPSTORE_SIGNING_CERT="$(SIGN_CRT)" bash "$(ready2publish_sign)" $(app_name) $(archive_path)

sign-release: verify-release
	@test -f "$(SIGN_KEY)" || (echo "Error: Missing signing key: $(SIGN_KEY) (set APP_CERT_KEY_PATH or install under ~/.nextcloud/certificates/ — see https://github.com/nextcloud/app-certificate-requests)"; exit 1)
	@test -f "$(SIGN_CRT)" || (echo "Error: Missing certificate: $(SIGN_CRT) (set APP_CERT_CRT_PATH or store at ~/.nextcloud/certificates/$(app_name).crt)"; exit 1)
	@test -f $(occ) || (echo "Error: occ not found at $(occ). Override with 'make sign-release occ=/path/to/occ'"; exit 1)
	@staging=$$(mktemp -d) && \
		trap 'rm -rf "$$staging"' EXIT && \
		tar -xzf $(archive_path) -C "$$staging" && \
		php $(occ) integrity:sign-app \
			--privateKey="$(SIGN_KEY)" \
			--certificate="$(SIGN_CRT)" \
			--path="$$staging/$(app_name)" && \
		tar --mode='u+rwX,go+rX,go-w' --owner=0 --group=0 --numeric-owner -czf $(archive_path) -C "$$staging" $(app_name)
	@echo "Signed archive updated at $(archive_path)"

release-signed: release sign-release verify-signature-manifest
	@echo "Release build + Nextcloud signature complete."

verify-release-assets:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@listing=$$(mktemp) && \
		trap 'rm -f "$$listing"' EXIT && \
		tar -tzf $(archive_path) | sed 's#^$(app_name)/##' | sort > "$$listing" && \
		missing=$$(for d in */; do \
			d=$${d%/}; \
			case "$$d" in \
				$(build_dir)|.env|.git|.github|.phpunit.result.cache|blob-report|composer.lock|docs|e2e|infection-security.json5|infection.json5|node_modules|package-lock.json|package.json|phpunit.xml|playwright-report|playwright.config.js|scripts|test-results|tests|vendor|node_modules*) continue ;; \
			esac; \
			find "$$d" -type f -not -path '*/node_modules/*' -not -path '*/.git/*' -not -name '.env.*' -not -name '*.key' -not -name '*.pem' -not -name '*.p12' -not -name '*.pfx'; \
		done | sort | while IFS= read -r f; do grep -qxF "$$f" "$$listing" || echo "$$f"; done) && \
		if [ -n "$$missing" ]; then \
			echo "Error: release archive is missing runtime files:"; \
			echo "$$missing"; \
			exit 1; \
		fi && \
		echo "Every runtime file is present in the archive."
