<?php

function link(mixed $pid, ?string $label, string $id): string
{
    return "&nbsp;" . (is_string($pid) ? text($pid) : '') . ($label ?? 'none') . " <a href='x.php?id=" . urlencode($id) . "'>" . ($pid ? 'H' : 'T') . "</a>";
}
?>
-----
<?php

function link(mixed $pid, ?string $label, string $id): string
{
    return "&nbsp;" . (is_string($pid) ? text($pid) : '') . ($label ?? 'none') . " <a href='x.php?" . \OpenEMR\Common\Http\QueryString::build(['id' => $id]) . "'>" . ($pid ? 'H' : 'T') . "</a>";
}
?>
