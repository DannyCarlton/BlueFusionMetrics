<?php
declare(strict_types=1);

/**
 * The public halves of the keys BlueFusionMetrics releases are signed with
 * (UPD-Q3 A; ReleaseKeys reads this). A site takes an update only when one
 * of them fits its signature. The private halves are Danny Carlton's alone:
 * never in this package, the repository or on any site.
 *
 * Two keys: the everyday one, and a spare kept somewhere else, for the day
 * the first is lost or must no longer be trusted. A release that changes
 * this list is itself signed with a key from the list before it.
 *
 * Changing this file on a site hands that site's updates to whoever holds
 * the new key.
 *
 * Empty means: no update can be taken (this copy was never given its keys).
 *
 * @return array<string,string> name => PEM public key
 */

return [
	// Made by Danny 2026-12-18. Its id: ac888cf2019b891f
	'everyday' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEArPkc62mIS1KR1sr7xQO6
/h1tPwPjU2E+UeqKP1SLg007akUZnzxAwodJEJ5TJ7u73MtCqF2Z68aAc8JbjaHY
fk0mZrW43nw4HutzoBpjnL3H259SFiRTFAdky28g6j0WrDm9GB+o3ONjCDHH/xED
R5Gb3rj3MULaxwM6ztBM/HQlz/ArRogsyTlY0+UpVcZsVAMqcpOAeknHtwK0e9yk
fGcnX+1XHz0TKuuT5Y/y0x59R7CtXb2OMxjcpDb4ntdvlCBe7TchdIDIsiONhB59
g4ZT3iC6uesJsaQXprALknimH52OWZvvaTvOv3HbuAf6LboUTh5T8GmC48DhX+mW
cyjnQoD1CbS7X7nJTRX4Z3hAPoH6qNrvTGutz8CL/5k8i8xiD+Y7wECHkywQpR75
KO1wIcG6hYeHznVeV3REOcYEPOdd77dh5KfhULgavT3esUgLG3An6yby9BWg8WmV
OqM8Q5JiX27rHrGWeia5uXeSsmg1Q91n3ORI/SmxuHShAgMBAAE=
-----END PUBLIC KEY-----
PEM,
	// Made by Danny 2026-12-18. Its id: 1bdae7dcdb251cb9
	'spare' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAvZ10HGsdDcQEskO39+/K
J2Uw4MGBgWHwTt+Gv3YT7UVvft6r6HGC7nUYeMkRx78HCKLk/2bfIEX1feeJ01oA
vVZWiL16Se3UrtYSLhVCeFgLoC4AwSq73WMJypKqqACK3e/RQSeJ2acFbdmw9+AZ
aqg3RfxTwD1hdp7IgHoL2jSueP4vT5TN5HScZ9Mb4344hYNW8I7Z5Com7cWLulmt
yY+NeFuqP8P3xAMG/YYOcyJLx3Pzx10zH1e1PHD/lNWmYZH3XwqgAbMfIX7zKO0m
IdbzH7ZekQWDLJ880WGn5WzNvGcKsOfNyuLdqhf+moguCtjjacywt9GcU+ELJkFN
wN2VhI2S2zoB1te3bV42hRTzzN76vy6qVkrX7XPnMktwLywgEJSh+fja0LKxvlHa
EaV/RsNjqd53fQf40nd5XyqA2ZQhuYHezGmG9E6vEo290Rd7sXK6kxDaq0UbssAW
CpZYseLHvU8oTFj2kCaNKMgsBiR9w0IfZUt+sseoW1urAgMBAAE=
-----END PUBLIC KEY-----
PEM,
	];
