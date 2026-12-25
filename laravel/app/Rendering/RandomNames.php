<?php

namespace App\Rendering;

/** Built-in name lists for "Random name" inputs (common first and family names, no real people). */
class RandomNames
{
    public const LISTS = [
        'pk_any' => 'Pakistani names (men and women)',
        'pk_male' => 'Pakistani names (men)',
        'pk_female' => 'Pakistani names (women)',
        'en_any' => 'English names (men and women)',
        'en_male' => 'English names (men)',
        'en_female' => 'English names (women)',
    ];

    public const STYLES = [
        'full' => 'First and last name',
        'first' => 'First name only',
    ];

    private const NAMES = [
        'pk' => [
            'male' => ['Ali', 'Ahmed', 'Hassan', 'Hussain', 'Usman', 'Bilal', 'Hamza', 'Umar', 'Zain', 'Saad', 'Faisal', 'Imran', 'Kashif', 'Adnan', 'Asad', 'Danish', 'Fahad', 'Haris', 'Junaid', 'Kamran', 'Nabeel', 'Owais', 'Rizwan', 'Salman', 'Shahid', 'Tariq', 'Waqas', 'Yasir', 'Zeeshan', 'Arslan', 'Talha', 'Abdullah', 'Ibrahim', 'Hammad', 'Shoaib', 'Naveed', 'Sohail', 'Waleed', 'Muneeb', 'Rehan'],
            'female' => ['Ayesha', 'Fatima', 'Zainab', 'Maryam', 'Hira', 'Sana', 'Amna', 'Maham', 'Iqra', 'Mahnoor', 'Areeba', 'Kiran', 'Sadia', 'Rabia', 'Nida', 'Saba', 'Mehwish', 'Hina', 'Anam', 'Laiba', 'Aiman', 'Bushra', 'Farah', 'Javeria', 'Komal', 'Nimra', 'Rimsha', 'Sidra', 'Uzma', 'Zara', 'Alina', 'Esha', 'Hafsa', 'Khadija', 'Noor', 'Saima', 'Tayyaba', 'Unaiza', 'Warda', 'Hamna'],
            'last' => ['Khan', 'Ahmed', 'Ali', 'Malik', 'Butt', 'Sheikh', 'Qureshi', 'Chaudhry', 'Raza', 'Hussain', 'Iqbal', 'Shah', 'Mirza', 'Siddiqui', 'Abbasi', 'Javed', 'Akhtar', 'Aslam', 'Bhatti', 'Cheema', 'Gill', 'Hashmi', 'Jutt', 'Rana', 'Riaz', 'Saleem', 'Tariq', 'Yousaf', 'Zafar', 'Anwar', 'Farooq', 'Haider', 'Nawaz', 'Rafiq', 'Shahzad', 'Awan', 'Baig', 'Durrani', 'Khattak', 'Niazi'],
        ],
        'en' => [
            'male' => ['James', 'John', 'Robert', 'Michael', 'David', 'William', 'Richard', 'Joseph', 'Thomas', 'Daniel', 'Matthew', 'Andrew', 'Ryan', 'Jack', 'Oliver', 'Harry', 'George', 'Noah', 'Liam', 'Ethan', 'Lucas', 'Mason', 'Logan', 'Henry', 'Samuel', 'Benjamin', 'Adam', 'Leo', 'Oscar', 'Charlie'],
            'female' => ['Mary', 'Emma', 'Olivia', 'Sophia', 'Emily', 'Ava', 'Isabella', 'Mia', 'Amelia', 'Grace', 'Chloe', 'Lily', 'Ella', 'Hannah', 'Sarah', 'Jessica', 'Lucy', 'Charlotte', 'Sophie', 'Alice', 'Ruby', 'Evie', 'Freya', 'Isla', 'Poppy', 'Holly', 'Megan', 'Laura', 'Rachel', 'Anna'],
            'last' => ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Miller', 'Davis', 'Wilson', 'Taylor', 'Clark', 'Lewis', 'Walker', 'Hall', 'Allen', 'Young', 'King', 'Wright', 'Scott', 'Green', 'Baker', 'Adams', 'Hill', 'Carter', 'Turner', 'Parker', 'Evans', 'Edwards', 'Collins', 'Stewart', 'Morris'],
        ],
    ];

    /** One random name from a list ("pk_female", style "full" → "Hira Malik"). */
    public static function pick(string $list, string $style = 'full'): string
    {
        [$region, $gender] = array_pad(explode('_', array_key_exists($list, self::LISTS) ? $list : 'pk_any'), 2, 'any');
        $names = self::NAMES[$region] ?? self::NAMES['pk'];
        $firsts = $gender === 'any' ? [...$names['male'], ...$names['female']] : $names[$gender];
        $first = $firsts[random_int(0, count($firsts) - 1)];

        return $style === 'first' ? $first : $first.' '.$names['last'][random_int(0, count($names['last']) - 1)];
    }

    /** The first name of a list (stable sample for admin previews). */
    public static function sample(string $list, string $style = 'full'): string
    {
        [$region, $gender] = array_pad(explode('_', array_key_exists($list, self::LISTS) ? $list : 'pk_any'), 2, 'any');
        $names = self::NAMES[$region] ?? self::NAMES['pk'];
        $first = ($gender === 'female' ? $names['female'] : $names['male'])[0];

        return $style === 'first' ? $first : $first.' '.$names['last'][0];
    }

    /** @return list<string> several different random names (the user's dice picks from them) */
    public static function many(string $list, string $style = 'full', int $count = 40): array
    {
        $out = [];
        for ($i = 0; $i < $count * 3 && count($out) < $count; $i++) {
            $out[self::pick($list, $style)] = true;
        }

        return array_keys($out);
    }
}
