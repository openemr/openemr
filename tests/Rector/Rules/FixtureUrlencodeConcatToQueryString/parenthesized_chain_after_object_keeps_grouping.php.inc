<?php

function link(\Stringable $base, string $id): string
{
    return $base . ('x.php?a=' . urlencode($id));
}
?>
-----
<?php

function link(\Stringable $base, string $id): string
{
    return $base . ('x.php?' . \OpenEMR\Common\Http\QueryString::build(['a' => $id]));
}
?>
