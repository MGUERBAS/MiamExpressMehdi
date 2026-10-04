<?php
// musiques_menu_helper.php
// Liste blanche des musiques sélectionnables par les propriétaires pour la page
// menu.php de leur restaurant. On ne stocke JAMAIS une URL venant du client :
// seule la clé est enregistrée en BDD (restaurants.musique_menu), l'URL réelle
// est toujours résolue côté serveur à partir de cette liste.

function fh_musiques_menu_disponibles(): array {
    return [
        'default' => ['label' => 'Par défaut (Nintendo eShop - July 2014)', 'url' => null],
        'eshop_sept2015' => ['label' => 'Nintendo eShop - September 2015', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/September 2015 Nintendo eShop Music.mp3'],
        'eshop_mai2019' => ['label' => 'Nintendo eShop - May 2019', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/23. May 2019 (3DS & Wii U).mp3'],
        'nte_talk_humor_01' => ['label' => 'NTE - Music_Talk_Humor_01', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Talk_Humor_01_Loop_bpm83_44.wav'],
        'nte_room_CoffeeBar_Close' => ['label' => 'NTE - Music_Sence_Room_CoffeeBar_Close', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_CoffeeBar_Close_bpm90_44.wav'],
        'nte_city_shop_basic' => ['label' => 'NTE - Music_City_Shop_Basic', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_Shop_Basic_bpm82_44.wav'],
        'nte_yijinran_normal_night' => ['label' => 'NTE - Music_City_YiJinRan_Normal_Night', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_YiJinRan_Normal_Night_bpm90_44.wav'],
        'nte_HuiZhanZhongXin_Day' => ['label' => 'NTE - Music_City_HuiZhanZhongXin_Day', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_HuiZhanZhongXin_Day_bpm115_44.wav'],
        'nte_car_modification_shop' => ['label' => 'NTE - Music_Car_Modification_Shop', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_Car_Modification_Shop_bpm160_44.wav'],
        'nte_city_room_clicky_fast_food' => ['label' => 'NTE - Music_Room_Clicky_Fast_Food', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_KaJiMa_bpm95_44.wav'],
        'nte_room_city_porsche' => ['label' => 'NTE - Music_Porsche_Shop', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_Porsche_bpm114_44.wav'],
        "hsr_La_messe_de_l'athee" => ['label' => "HSR - La Messe de l'athée", 'url' => "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/La Messe de l'athée.mp3"],
        'eshop_dsi' => ['label' => 'Nintendo eShop DSi Theme', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Nintendo DSi Shop Theme (High Quality, 2019 Remastered).mp3'],
        'rustboro_city_pokemon' => ['label' => 'Mérouville - Pokémon Ruby Oméga & Sapphire Alpha', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Rustboro City - Pokémon Omega Ruby & Alpha Sapphire OST.mp3'],
        // 'acnh_mairie' => ['label' => '🏝️ Animal Crossing - Mairie', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Mairie - Animal Crossing New Horizons OST.mp3'],
        // 'wiiu_mii_editor' => ['label' => '🎨 Wii U - Mii Editor', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Mii Editor - Mii Maker (Wii U) OST.mp3'],
        // 'wiiu_compte' => ['label' => '⚙️ Wii U - Paramètres du compte', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Account Settings Wii U System Music.mp3'],
        // 'switch_news' => ['label' => '📰 Nintendo Switch - News', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/News - Nintendo Switch Music.mp3'],
    ];
}

/**
 * Résout la clé stockée en BDD vers une URL de musique jouable.
 * Retourne null si "default" ou clé inconnue → l'appelant garde son comportement actuel.
 */
function fh_resoudre_musique_menu(?string $cle): ?string {
    if (!$cle) return null;
    $musiques = fh_musiques_menu_disponibles();
    return $musiques[$cle]['url'] ?? null;
}