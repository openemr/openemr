<?php

function link(mixed $label, array $row): string
{
    return 'x.php?a=' . urlencode($label) . '&b=' . urlencode($row['b']) . '&csrf_token_form=' . \OpenEMR\Common\Csrf\CsrfUtils::collectCsrfToken();
}
?>
-----
<?php

function link(mixed $label, array $row): string
{
    return 'x.php?' . \OpenEMR\Common\Http\QueryString::buildUntyped([
        'a' => $label,
        'b' => $row['b'],
        'csrf_token_form' => \OpenEMR\Common\Csrf\CsrfUtils::collectCsrfToken(),
    ]);
}
?>
