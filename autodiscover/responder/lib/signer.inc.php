<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

declare(strict_types=1);

/**
 * Signs Apple configuration profiles (CMS SignedData, DER, content attached) so
 * iOS/macOS show "Signed by <name>" and "Verified" instead of "Not Signed".
 *
 * Uses a certificate of its own (cli.php signing), not the TLS key of the vhost:
 * the responder has to read this key, the TLS key stays root-only.
 */
final class AutodiscoverSigner
{
	public function __construct(
		private readonly string $cert_file,
		private readonly string $key_file,
		private readonly string $chain_file,
		private readonly string $tmp_dir,
	) {
	}

	public static function fromConfig(array $cfg, ?string $tmp_dir): ?self
	{
		if (empty($cfg['profile_signing']) || $tmp_dir === null) {
			return null;
		}
		$dir = rtrim((string) ($cfg['signing_dir'] ?? '/etc/ispconfig-autodiscover/signing'), '/');
		$signer = new self($dir . '/profile.crt', $dir . '/profile.key', $dir . '/chain.crt', $tmp_dir);
		if (!$signer->usable()) {
			// wanted but impossible: say so, the profile goes out unsigned otherwise without a trace
			error_log('autodiscover: profile_signing is on but certificate/key in ' . $dir . ' are not readable or cache_dir is not private: profiles are delivered unsigned');
			return null;
		}
		return $signer;
	}

	public function usable(): bool
	{
		// The unsigned profile is written to tmp_dir: only a directory closed to everyone else
		return is_readable($this->cert_file) && is_readable($this->key_file) && AutodiscoverStore::isPrivateDir($this->tmp_dir);
	}

	/** @return string|null DER-encoded signed profile, null when signing failed (then send it unsigned) */
	public function sign(string $plist): ?string
	{
		$in = tempnam($this->tmp_dir, 'plist');
		$out = tempnam($this->tmp_dir, 'signed');
		// tempnam falls back to the system temp dir when tmp_dir is not writable: then do not sign
		if ($in === false || $out === false || realpath(dirname($in)) !== realpath($this->tmp_dir) || realpath(dirname($out)) !== realpath($this->tmp_dir)) {
			foreach ([$in, $out] as $f) {
				if ($f !== false) {
					@unlink($f);
				}
			}
			error_log('autodiscover: signing skipped, ' . $this->tmp_dir . ' is not writable (profile delivered unsigned)');
			return null;
		}
		try {
			chmod($in, 0600);
			chmod($out, 0600);
			file_put_contents($in, $plist);
			$ok = openssl_cms_sign(
				$in,
				$out,
				'file://' . $this->cert_file,
				'file://' . $this->key_file,
				null,
				OPENSSL_CMS_BINARY,
				OPENSSL_ENCODING_DER,
				is_readable($this->chain_file) ? $this->chain_file : null,
			);
			if (!$ok) {
				error_log('autodiscover: signing the profile failed: ' . openssl_error_string());
				return null;
			}
			return (string) file_get_contents($out);
		} finally {
			@unlink($in);
			@unlink($out);
		}
	}
}
