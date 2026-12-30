<?php

function trailing(string $id): string
{
    return 'x.php?id=' . urlencode($id) . '';
}

function between(string $id): string
{
    return 'x.php?id=' . urlencode($id) . '' . '&mode=edit';
}
?>
-----
<?php

function trailing(string $id): string
{
    return 'x.php?' . \OpenEMR\Common\Http\QueryString::build(['id' => $id]);
}

function between(string $id): string
{
    return 'x.php?' . \OpenEMR\Common\Http\QueryString::build(['id' => $id, 'mode' => 'edit']);
}
?>
