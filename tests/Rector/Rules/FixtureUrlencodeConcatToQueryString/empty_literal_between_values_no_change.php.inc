<?php

function link(string $id, string $suffix): string
{
    return 'x.php?id=' . urlencode($id) . '' . urlencode($suffix);
}
